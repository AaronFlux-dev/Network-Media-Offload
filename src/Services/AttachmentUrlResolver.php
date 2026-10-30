<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Services;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\MediaObjectRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Storage\DeliveryUrl;
use NetworkMediaOffload\Support\AttachmentRelativePath;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Once retention has removed an attachment's local files, WordPress
 * still needs to serve it from somewhere. This resolves the bucket URL
 * for a specific file when the local copy is gone, or returns null to
 * mean "let WordPress do its normal thing" otherwise.
 */
final class AttachmentUrlResolver
{
    private const ELEMENTOR_INLINE_SVG_META_KEY = '_elementor_inline_svg';
    private const ELEMENTOR_CUSTOM_FONTS_STYLE_HANDLE = 'elementor-pro-custom-fonts';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly MediaObjectRepository $objects = new MediaObjectRepository(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository()
    ) {
    }

    public function register(): void
    {
        add_filter('wp_get_attachment_url', [$this, 'filterAttachmentUrl'], 10, 2);
        add_filter('image_downsize', [$this, 'filterImageDownsize'], 10, 3);
        add_filter('wp_calculate_image_srcset', [$this, 'filterSrcset'], 10, 5);
        add_filter('get_post_metadata', [$this, 'filterElementorInlineSvgMeta'], 10, 5);
        add_filter('the_content', [$this, 'filterContent'], 100);
        add_filter('widget_text', [$this, 'filterContent'], 100);
        add_filter('widget_text_content', [$this, 'filterContent'], 100);
        add_filter('elementor/frontend/the_content', [$this, 'filterContent'], 100);
        add_action('wp_print_styles', [$this, 'rewriteElementorCustomFontsInlineStyle'], PHP_INT_MAX);
        add_action('template_redirect', [$this, 'redirectMissingUploadToBucket']);
    }

    /**
     * None of the filters above help a request for the raw uploads URL
     * itself — a link pasted into an email, a bookmark, a third-party
     * hotlink — since nothing ever renders that URL through WordPress
     * for a filter to intercept. Once retention removes the local file,
     * that request just 404s. This only runs once WordPress has already
     * decided the request is a 404, so it never competes with a normal
     * page/attachment-page match.
     */
    public function redirectMissingUploadToBucket(): void
    {
        if (! is_404()) {
            return;
        }

        $relativePath = $this->requestedUploadRelativePath();

        if ($relativePath === null) {
            return;
        }

        $url = $this->resolveRelativePath($relativePath);

        if ($url === null) {
            return;
        }

        // wp_safe_redirect() would reject the bucket's host (it isn't
        // this site's own domain) and silently send visitors to
        // home_url() instead — the opposite of what this is for.
        wp_redirect($url, 302);
        exit;
    }

    private function requestedUploadRelativePath(): ?string
    {
        $requestPath = wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        if (! is_string($requestPath) || $requestPath === '') {
            return null;
        }

        $baseUrlPath = wp_parse_url(wp_get_upload_dir()['baseurl'], PHP_URL_PATH);

        if (! is_string($baseUrlPath) || $baseUrlPath === '') {
            return null;
        }

        $prefix = trailingslashit($baseUrlPath);

        if (! str_starts_with($requestPath, $prefix)) {
            return null;
        }

        return ltrim(rawurldecode(substr($requestPath, strlen($prefix))), '/');
    }

    public function filterAttachmentUrl(string $url, int $attachmentId): string
    {
        $relativePath = AttachmentRelativePath::original($attachmentId);

        if ($relativePath === null) {
            return $url;
        }

        return $this->resolve($attachmentId, $relativePath) ?? $url;
    }

    /**
     * @param mixed $default
     * @param int|string|array<int, int> $size
     * @return mixed
     */
    public function filterImageDownsize($default, int $attachmentId, $size)
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (! is_array($metadata)) {
            return $default;
        }

        if ($size === 'full') {
            // A non-image attachment has no full-size "image" beyond
            // the file itself; wp_get_attachment_url handles that.
            if (! wp_attachment_is_image($attachmentId)) {
                return $default;
            }

            $relativePath = AttachmentRelativePath::original($attachmentId);
            $width = (int) ($metadata['width'] ?? 0);
            $height = (int) ($metadata['height'] ?? 0);
            $isIntermediate = false;
        } else {
            // Use WordPress's own intermediate-size selection so named
            // sizes and arbitrary [width, height] requests behave the
            // same way core would, including PDF preview thumbnails.
            $intermediate = AttachmentRelativePath::forRequestedSize($attachmentId, $size, $metadata);

            if ($intermediate === null) {
                return $default;
            }

            $relativePath = $intermediate['relativeLocalPath'];
            $width = $intermediate['width'];
            $height = $intermediate['height'];
            $isIntermediate = true;
        }

        if ($relativePath === null) {
            return $default;
        }

        $url = $this->resolve($attachmentId, $relativePath);

        if ($url !== null) {
            return [$url, $width, $height, $isIntermediate];
        }

        // If the local original is gone, returning false/default lets
        // WordPress build a guessed remote derivative URL by replacing
        // the original filename in the resolved bucket URL. Do not let
        // an unverified derivative path become trusted that way.
        if (! $this->hasLocalFile(AttachmentRelativePath::original($attachmentId))) {
            $localUrl = $this->localUrlIfFileExists($relativePath);

            if ($localUrl !== null) {
                return [$localUrl, $width, $height, $isIntermediate];
            }

            $fallback = $this->verifiedOriginalFallback($attachmentId, $metadata, $size);

            if ($fallback !== null) {
                return $fallback;
            }
        }

        return $default;
    }

    /**
     * WordPress's own wp_calculate_image_srcset() rebuilds every size's
     * URL straight from the local uploads path, ignoring whatever
     * wp_get_attachment_url/image_downsize already resolved. It needs
     * its own filter, not a side effect of the other two.
     *
     * @param array<int, array{url: string, descriptor: string, value: int}> $sources
     * @param array{width: int, height: int} $sizeArray
     * @param array<string, mixed> $imageMeta
     * @return array<int, array{url: string, descriptor: string, value: int}>
     */
    public function filterSrcset(array $sources, array $sizeArray, string $imageSrc, array $imageMeta, int $attachmentId): array
    {
        $relativePathsByBasename = $this->relativePathsByBasename($imageMeta);

        if ($relativePathsByBasename === []) {
            return $sources;
        }

        foreach ($sources as $width => $source) {
            $relativePath = $relativePathsByBasename[wp_basename($source['url'])] ?? null;

            if ($relativePath === null) {
                continue;
            }

            $resolvedUrl = $this->resolve($attachmentId, $relativePath);

            if ($resolvedUrl !== null) {
                $sources[$width]['url'] = $resolvedUrl;
            }
        }

        return $sources;
    }

    public function filterContent(string $content): string
    {
        if ($content === '') {
            return $content;
        }

        if (! $this->shouldRewriteContentUrls()) {
            return $content;
        }

        $content = $this->replaceContentUrls($content, false);
        $content = $this->replaceContentUrls($content, true);

        return $content;
    }

    /**
     * Elementor Pro's Custom Fonts module bakes each font file's
     * resolved URL into this one inline stylesheet's `@font-face` rules
     * when the font is saved, rather than calling
     * wp_get_attachment_url() again on every render — so once local
     * retention removes the font file, the URL filters above never get
     * a chance to point it at the bucket, and the browser 404s on the
     * stale local path. Rewritten the same way embedded content URLs
     * already are, since this is the same "static uploads URL baked
     * into rendered output" problem, just in a `<style>` block instead
     * of post content.
     */
    public function rewriteElementorCustomFontsInlineStyle(): void
    {
        if (! $this->shouldRewriteContentUrls()) {
            return;
        }

        $styles = wp_styles();
        $handle = self::ELEMENTOR_CUSTOM_FONTS_STYLE_HANDLE;

        if (! isset($styles->registered[$handle])) {
            return;
        }

        $inlineStyles = $styles->registered[$handle]->extra['after'] ?? null;

        if (! is_array($inlineStyles) || $inlineStyles === []) {
            return;
        }

        $styles->registered[$handle]->extra['after'] = array_map(
            fn ($css) => is_string($css) ? $this->replaceContentUrls($css, false) : $css,
            $inlineStyles
        );
    }

    private function shouldRewriteContentUrls(): bool
    {
        if (! $this->siteSettings->get(get_current_blog_id())->rewriteEmbeddedUploadUrls) {
            return false;
        }

        if (function_exists('is_admin') && is_admin()) {
            return false;
        }

        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return false;
        }

        if ($this->isRestRequest()) {
            return false;
        }

        if ($this->isElementorEditorContext()) {
            return false;
        }

        return true;
    }

    private function isRestRequest(): bool
    {
        if (function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request()) {
            return true;
        }

        return defined('REST_REQUEST') && REST_REQUEST;
    }

    private function isElementorEditorContext(): bool
    {
        if (! class_exists('\Elementor\Plugin')) {
            return false;
        }

        $plugin = \Elementor\Plugin::$instance ?? null;

        if (! is_object($plugin)) {
            return false;
        }

        if (isset($plugin->editor)
            && is_object($plugin->editor)
            && method_exists($plugin->editor, 'is_edit_mode')
            && $plugin->editor->is_edit_mode()
        ) {
            return true;
        }

        if (! isset($plugin->preview) || ! is_object($plugin->preview)) {
            return false;
        }

        foreach (['is_preview_mode', 'is_preview'] as $method) {
            if (method_exists($plugin->preview, $method) && $plugin->preview->{$method}()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Elementor's uploaded-SVG icon renderer inlines `_elementor_inline_svg`
     * first, then falls back to `get_attached_file()` + `file_exists()`.
     * Once retention has removed the local SVG, that fallback returns an
     * empty icon even though the verified bucket object is public. Provide
     * the same SVG contents only for Elementor's exact cache key.
     *
     * @param mixed $value
     * @return mixed
     */
    public function filterElementorInlineSvgMeta($value, int $attachmentId, string $metaKey, bool $single, string $metaType = 'post')
    {
        if ($value !== null || $metaType !== 'post' || ! $single || $metaKey !== self::ELEMENTOR_INLINE_SVG_META_KEY) {
            return $value;
        }

        if (get_post_mime_type($attachmentId) !== 'image/svg+xml') {
            return $value;
        }

        if ($this->storedElementorInlineSvgExists($attachmentId)) {
            return $value;
        }

        $relativePath = AttachmentRelativePath::original($attachmentId);

        if ($relativePath === null) {
            return $value;
        }

        $url = $this->resolve($attachmentId, $relativePath);

        if ($url === null) {
            return $value;
        }

        $response = wp_remote_get($url, ['timeout' => 10]);

        if (is_wp_error($response)) {
            return $value;
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);

        if ($statusCode < 200 || $statusCode >= 300) {
            return $value;
        }

        $svg = wp_remote_retrieve_body($response);

        if (! is_string($svg) || $svg === '' || stripos($svg, '<svg') === false) {
            return $value;
        }

        $svg = $this->sanitizeElementorSvg($svg);

        if ($svg === '') {
            return $value;
        }

        $this->cacheElementorInlineSvg($attachmentId, $svg);

        return $svg;
    }

    private function storedElementorInlineSvgExists(int $attachmentId): bool
    {
        if (! function_exists('remove_filter') || ! function_exists('add_filter') || ! function_exists('get_post_meta')) {
            return false;
        }

        remove_filter('get_post_metadata', [$this, 'filterElementorInlineSvgMeta'], 10);

        try {
            return get_post_meta($attachmentId, self::ELEMENTOR_INLINE_SVG_META_KEY, true) !== '';
        } finally {
            add_filter('get_post_metadata', [$this, 'filterElementorInlineSvgMeta'], 10, 5);
        }
    }

    private function sanitizeElementorSvg(string $svg): string
    {
        if (! class_exists('\Elementor\Core\Utils\Svg\Svg_Sanitizer')) {
            return $svg;
        }

        $validSvg = (new \Elementor\Core\Utils\Svg\Svg_Sanitizer())->sanitize($svg);

        return $validSvg === false ? '' : $validSvg;
    }

    private function cacheElementorInlineSvg(int $attachmentId, string $svg): void
    {
        if (function_exists('update_post_meta')) {
            update_post_meta($attachmentId, self::ELEMENTOR_INLINE_SVG_META_KEY, $svg);
        }
    }

    private function replaceContentUrls(string $content, bool $slashesEscaped): string
    {
        $uploadsMarker = $slashesEscaped ? '\/wp-content\/uploads\/' : '/wp-content/uploads/';

        if (! str_contains($content, $uploadsMarker)) {
            return $content;
        }

        // Parens are excluded from both the boundary and the path
        // itself (not just quotes/whitespace/angle-brackets) so an
        // unquoted CSS url(/wp-content/uploads/...) is matched too —
        // WordPress's own sanitize_file_name() strips parens from every
        // uploaded filename, so neither can ever be a real path
        // character here.
        $boundary = '(?<![A-Za-z0-9._~:\/?\#\[\]@!$&*+,;=%-])';
        $origin = $slashesEscaped
            ? '(?:(?:https?:)?\\\\/\\\\/[^"\'<>\s()]*?)?'
            : '(?:(?:https?:)?//[^"\'<>\s()]*?)?';
        $pattern = '#' . $boundary . '(?P<url>' . $origin . preg_quote($uploadsMarker, '#') . '(?P<path>[^"\'<>\s()]+))#';

        return (string) preg_replace_callback($pattern, function (array $matches) use ($slashesEscaped): string {
            [$relativePath, $suffix] = $this->splitMatchedUrlPath($matches['path'], $slashesEscaped);
            $resolvedUrl = $this->resolveRelativePath($relativePath);

            if ($resolvedUrl === null) {
                return $matches['url'];
            }

            return ($slashesEscaped ? str_replace('/', '\/', $resolvedUrl) : $resolvedUrl) . $suffix;
        }, $content);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitMatchedUrlPath(string $matchedPath, bool $slashesEscaped): array
    {
        $path = $slashesEscaped ? str_replace('\/', '/', $matchedPath) : $matchedPath;
        $suffixOffset = strcspn($path, '?#');
        $relativePath = substr($path, 0, $suffixOffset);
        $suffix = substr($path, $suffixOffset);

        if ($slashesEscaped) {
            $suffix = str_replace('/', '\/', $suffix);
        }

        return [ltrim(str_replace('\\', '/', rawurldecode($relativePath)), '/'), $suffix];
    }

    private function resolveRelativePath(string $relativeLocalPath): ?string
    {
        if ($relativeLocalPath === '') {
            return null;
        }

        $fileRow = $this->objectFiles->findVerifiedCurrentByRelativePath(get_current_blog_id(), $relativeLocalPath);

        if ($fileRow === null || $this->hasLocalFile($relativeLocalPath)) {
            return null;
        }

        return DeliveryUrl::build(
            $fileRow->bucketName,
            $this->networkSettings->get()->region,
            $fileRow->deliveryDomain,
            $fileRow->objectKey
        );
    }

    /**
     * Every relative-to-uploads-basedir path this attachment could
     * have, keyed by filename. Built from the exact $imageMeta the
     * srcset filter already received, not a fresh metadata fetch.
     *
     * @param array<string, mixed> $imageMeta
     * @return array<string, string>
     */
    private function relativePathsByBasename(array $imageMeta): array
    {
        if (! isset($imageMeta['file']) || ! is_string($imageMeta['file'])) {
            return [];
        }

        $original = $imageMeta['file'];
        $map = [wp_basename($original) => $original];

        $dir = dirname($original);
        $dir = ($dir === '.' || $dir === '') ? '' : trailingslashit($dir);

        foreach ($imageMeta['sizes'] ?? [] as $size) {
            if (! isset($size['file']) || ! is_string($size['file'])) {
                continue;
            }

            $map[$size['file']] = $dir . $size['file'];
        }

        return $map;
    }

    private function resolve(int $attachmentId, string $relativeLocalPath): ?string
    {
        $blogId = get_current_blog_id();
        $mediaObject = $this->objects->findByAttachment($blogId, $attachmentId);

        if ($mediaObject === null || ! $mediaObject->isServedFromBucket()) {
            return null;
        }

        $fileRow = $this->objectFiles->findByRelativePath($mediaObject->id, $mediaObject->currentRevision, $relativeLocalPath);

        if ($fileRow === null || ! $fileRow->isVerified()) {
            return null;
        }

        $absoluteLocalPath = trailingslashit(wp_get_upload_dir()['basedir']) . $relativeLocalPath;

        if (file_exists($absoluteLocalPath)) {
            return null;
        }

        // bucket_name/delivery_domain come from the file row itself:
        // pinned to what was actually true when this file was pushed,
        // not recomputed from current network/site settings.
        return DeliveryUrl::build(
            $fileRow->bucketName,
            $this->networkSettings->get()->region,
            $fileRow->deliveryDomain,
            $fileRow->objectKey
        );
    }

    private function hasLocalFile(?string $relativeLocalPath): bool
    {
        if ($relativeLocalPath === null) {
            return false;
        }

        return file_exists(trailingslashit(wp_get_upload_dir()['basedir']) . $relativeLocalPath);
    }

    private function localUrlIfFileExists(string $relativeLocalPath): ?string
    {
        if (! $this->hasLocalFile($relativeLocalPath)) {
            return null;
        }

        return trailingslashit(wp_get_upload_dir()['baseurl']) . str_replace('\\', '/', $relativeLocalPath);
    }

    /**
     * @param int|string|array<int, int> $size
     * @param array<string, mixed> $metadata
     * @return array{0: string, 1: int, 2: int, 3: bool}|null
     */
    private function verifiedOriginalFallback(int $attachmentId, array $metadata, int|string|array $size): ?array
    {
        $relativeOriginal = AttachmentRelativePath::original($attachmentId);

        if ($relativeOriginal === null) {
            return null;
        }

        $originalUrl = $this->resolve($attachmentId, $relativeOriginal);

        if ($originalUrl === null) {
            return null;
        }

        $width = (int) ($metadata['width'] ?? 0);
        $height = (int) ($metadata['height'] ?? 0);

        if ($width > 0 || $height > 0) {
            [$width, $height] = image_constrain_size_for_editor($width, $height, $size);
        }

        return [$originalUrl, $width, $height, false];
    }
}
