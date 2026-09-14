<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\QueueDrainService;
use NetworkMediaOffload\Services\TestConnectionService;
use NetworkMediaOffload\Support\ObjectKeyPreview;
use NetworkMediaOffload\Support\Secrets;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Network Admin -> Settings -> Network Media Offload.
 *
 * Deliberately thin: every branch here either renders a view or hands
 * off to a repository/service. No business logic lives in this class
 * itself, per plan/09-CODING-STANDARDS.md.
 */
final class NetworkSettingsController
{
    public const PAGE_SLUG = 'network-media-offload';
    private const SAVE_NONCE_ACTION = 'network_media_offload_save_settings';
    private const TEST_NONCE_ACTION = 'network_media_offload_test_connection';
    private const QUEUE_DRAIN_NONCE_ACTION = 'network_media_offload_queue_drain';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly TestConnectionService $testConnectionService = new TestConnectionService(),
        private readonly QueueDrainService $queueDrainService = new QueueDrainService()
    ) {
    }

    public function register(): void
    {
        add_action('network_admin_menu', [$this, 'registerMenu']);
        add_action('network_admin_edit_' . self::PAGE_SLUG, [$this, 'handleSave']);
        add_action('wp_ajax_network_media_offload_test_connection', [$this, 'handleTestConnection']);
        add_action('wp_ajax_network_media_offload_start_queue_drain', [$this, 'handleStartQueueDrain']);
        add_action('wp_ajax_network_media_offload_tick_queue_drain', [$this, 'handleTickQueueDrain']);
        add_action('wp_ajax_network_media_offload_stop_queue_drain', [$this, 'handleStopQueueDrain']);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueAssets']);
    }

    public function maybeEnqueueAssets(): void
    {
        if (($_GET['page'] ?? '') !== self::PAGE_SLUG) {
            return;
        }

        wp_enqueue_style(
            'network-media-offload-admin',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-network-settings.css',
            [],
            NETWORK_MEDIA_OFFLOAD_VERSION
        );

        wp_enqueue_style('network-media-offload-bulk-popup');
        wp_enqueue_script('network-media-offload-bulk-popup');
        wp_enqueue_script('network-media-offload-confirmable-toggle');

        wp_enqueue_script(
            'network-media-offload-admin',
            NETWORK_MEDIA_OFFLOAD_URL . 'assets/admin-network-settings.js',
            ['network-media-offload-bulk-popup', 'network-media-offload-confirmable-toggle'],
            NETWORK_MEDIA_OFFLOAD_VERSION,
            true
        );

        wp_localize_script('network-media-offload-admin', 'networkMediaOffloadSettings', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'testNonce' => wp_create_nonce(self::TEST_NONCE_ACTION),
            'queueDrainNonce' => wp_create_nonce(self::QUEUE_DRAIN_NONCE_ACTION),
            'i18n' => [
                'testing' => __('Testing…', 'network-media-offload'),
                'testConnection' => __('Test Connection', 'network-media-offload'),
                'confirmDeleteOnDelete' => __(
                    'From now on, deleting a media file in WordPress will also permanently delete it from the bucket on every site in this network. This cannot be undone once a file is deleted. Continue?',
                    'network-media-offload'
                ),
                'confirmRemoveDataOnUninstall' => __(
                    'From now on, deleting this plugin through wp-admin will permanently erase all of its settings and offload history network-wide. This does not touch anything already in the bucket. Continue?',
                    'network-media-offload'
                ),
                'enterCredentialsFirst' => __(
                    'Enter an access key and secret key before testing the connection.',
                    'network-media-offload'
                ),
                'queueDrainTitle' => __('Process queue now', 'network-media-offload'),
                'closeButton' => __('Close', 'network-media-offload'),
                'stopButton' => __('Stop', 'network-media-offload'),
                'stopping' => __('Stopping…', 'network-media-offload'),
                'starting' => __('Starting…', 'network-media-offload'),
                'queueDrainProgress' => __('Processed %1$d job(s) so far. %2$d still waiting.', 'network-media-offload'),
                'queueDrainStopped' => __('Stopped watching. Any jobs already processed stay processed — nothing is undone.', 'network-media-offload'),
                'error' => __('Something went wrong. Try reloading this page.', 'network-media-offload'),
            ],
        ]);
    }

    public function registerMenu(): void
    {
        add_menu_page(
            __('Network Media Offload', 'network-media-offload'),
            __('Network Media Offload', 'network-media-offload'),
            'manage_network_options',
            self::PAGE_SLUG,
            [$this, 'renderPage'],
            'dashicons-cloud-upload'
        );
    }

    public function renderPage(): void
    {
        if (! current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'network-media-offload'));
        }

        $settings = $this->networkSettings->get();

        $view = [
            'settings' => $settings,
            'siteSettings' => $this->siteSettings->getAllForNetwork(),
            'pageSlug' => self::PAGE_SLUG,
            'saveNonceAction' => self::SAVE_NONCE_ACTION,
            'testNonce' => wp_create_nonce(self::TEST_NONCE_ACTION),
            'sharedPreview' => ObjectKeyPreview::forSharedMode(),
            'dedicatedPreview' => ObjectKeyPreview::forDedicatedMode(),
            'accessKeyMasked' => $settings->accessKey !== '' ? Secrets::mask($settings->accessKey) : '',
            'secretKeyMasked' => $settings->secretKey !== '' ? Secrets::mask($settings->secretKey) : '',
            'justUpdated' => isset($_GET['updated']),
        ];

        extract($view, EXTR_SKIP);

        require NETWORK_MEDIA_OFFLOAD_PATH . 'src/Admin/views/network-settings.php';
    }

    public function handleSave(): void
    {
        if (! current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::SAVE_NONCE_ACTION);

        $region = sanitize_text_field(wp_unslash($_POST['region'] ?? ''));
        $accessKeyInput = sanitize_text_field(wp_unslash($_POST['access_key'] ?? ''));
        $secretKeyInput = sanitize_text_field(wp_unslash($_POST['secret_key'] ?? ''));
        $bucketMode = ($_POST['bucket_mode'] ?? 'shared') === 'dedicated' ? 'dedicated' : 'shared';
        $sharedBucketName = sanitize_text_field(wp_unslash($_POST['shared_bucket_name'] ?? ''));
        $sharedDeliveryDomain = $this->sanitizeDomain($_POST['shared_delivery_domain'] ?? '');

        $current = $this->networkSettings->get();

        // Turning this setting on requires the one-time confirmation
        // dialog to have actually been confirmed client-side first —
        // plan/05-ADMIN-UI.md §2, plan/02-SAFETY.md rule 8.
        $deleteOnDelete = ConfirmableToggle::requestedFromPost('delete_remote_on_attachment_delete')
            && ConfirmableToggle::permitted(
                $current->deleteRemoteOnAttachmentDelete,
                ConfirmableToggle::confirmedFromPost('delete_remote_on_attachment_delete')
            );

        // Same "requires this submit's own confirmation, unless already
        // on" pattern as delete-on-delete above — Safety Rule 8.
        $removeDataOnUninstall = ConfirmableToggle::requestedFromPost('remove_data_on_uninstall')
            && ConfirmableToggle::permitted(
                $current->removeDataOnUninstall,
                ConfirmableToggle::confirmedFromPost('remove_data_on_uninstall')
            );

        $this->networkSettings->save(
            $region,
            $accessKeyInput !== '' ? $accessKeyInput : null,
            $secretKeyInput !== '' ? $secretKeyInput : null,
            $bucketMode,
            $sharedBucketName,
            $sharedDeliveryDomain,
            $deleteOnDelete,
            $removeDataOnUninstall
        );

        $this->saveDedicatedBuckets();

        // A top-level menu page (registerMenu() below) is served
        // through network/admin.php, not network/settings.php — this
        // has to match wherever the menu actually is, or the redirect
        // lands on a page that doesn't know this slug.
        wp_safe_redirect(add_query_arg(
            ['page' => self::PAGE_SLUG, 'updated' => '1'],
            network_admin_url('admin.php')
        ));
        exit;
    }

    public function handleTestConnection(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::TEST_NONCE_ACTION);

        $result = $this->testConnectionService->run(
            region: sanitize_text_field(wp_unslash($_POST['region'] ?? '')),
            accessKey: sanitize_text_field(wp_unslash($_POST['access_key'] ?? '')),
            secretKey: sanitize_text_field(wp_unslash($_POST['secret_key'] ?? '')),
            bucketMode: ($_POST['bucket_mode'] ?? null) === 'dedicated' ? 'dedicated' : 'shared',
            sharedBucketName: sanitize_text_field(wp_unslash($_POST['shared_bucket_name'] ?? '')),
            dedicatedBucketNames: $this->dedicatedBucketNamesFromPost()
        );

        if ($result->success) {
            wp_send_json_success(['message' => $result->message]);
        }

        wp_send_json_error(['message' => $result->message]);
    }

    /**
     * A manual "run the dispatcher now, repeatedly" trigger — found
     * missing during a real-world usage audit: QueueHealthNotice tells
     * an admin the queue is stuck, but the only fix it points at is a
     * real server-level crontab, which most admins on a managed host
     * can't set up. This doesn't replace that (WP-CLI is explicitly
     * out of scope for this plugin), it just gives a same-visit way to
     * actually move the queue forward instead of only ever describing
     * how to. See plan/07-OPEN-QUESTIONS.md #30. Now a progress popup
     * that keeps ticking until the network-wide queue is empty or the
     * admin stops watching, rather than one click processing one small
     * batch and redirecting.
     */
    public function handleStartQueueDrain(): void
    {
        $this->requireQueueDrainAjaxCapability();

        wp_send_json_success($this->queueDrainService->start());
    }

    public function handleTickQueueDrain(): void
    {
        $this->requireQueueDrainAjaxCapability();

        BatchAjaxResponses::tick(
            $this->queueDrainService->tick(),
            __('No queue-processing run is currently in progress.', 'network-media-offload')
        );
    }

    public function handleStopQueueDrain(): void
    {
        $this->requireQueueDrainAjaxCapability();

        wp_send_json_success($this->queueDrainService->stop());
    }

    private function requireQueueDrainAjaxCapability(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::QUEUE_DRAIN_NONCE_ACTION);
    }

    private function saveDedicatedBuckets(): void
    {
        $names = $_POST['dedicated_bucket'] ?? null;

        if (! is_array($names)) {
            return;
        }

        $domains = is_array($_POST['dedicated_delivery_domain'] ?? null)
            ? $_POST['dedicated_delivery_domain']
            : [];

        foreach ($names as $blogId => $bucketName) {
            $blogId = (int) $blogId;

            // A crafted request can send an array where a string is
            // expected (e.g. dedicated_bucket[5][]=x) — sanitize_text_field()
            // has a `string` parameter type in modern WordPress, so
            // this isn't just a garbage-value risk, it's an uncaught
            // TypeError risk. See plan/07-OPEN-QUESTIONS.md #38.
            if ($blogId <= 0 || ! is_string($bucketName)) {
                continue;
            }

            $this->siteSettings->saveDedicatedBucket(
                $blogId,
                sanitize_text_field(wp_unslash($bucketName)),
                $this->sanitizeDomain($domains[$blogId] ?? '')
            );
        }
    }

    /**
     * @return array<int, string>|null
     */
    private function dedicatedBucketNamesFromPost(): ?array
    {
        if (! array_key_exists('dedicated_bucket', $_POST)) {
            return null;
        }

        $names = $_POST['dedicated_bucket'];

        if (! is_array($names)) {
            return [];
        }

        $result = [];

        foreach ($names as $blogId => $bucketName) {
            $blogId = (int) $blogId;

            if ($blogId <= 0 || ! is_string($bucketName)) {
                continue;
            }

            $result[$blogId] = sanitize_text_field(wp_unslash($bucketName));
        }

        return $result;
    }

    private function sanitizeDomain(mixed $value): ?string
    {
        $value = trim(sanitize_text_field(wp_unslash((string) $value)));

        return $value === '' ? null : $value;
    }
}
