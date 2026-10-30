<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\BucketStateRepository;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Support\InstallFingerprint;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The network screen's "This install" section and the notices that go
 * with it (Phase 8, Safety Rule 13): claim the buckets, make this the live
 * install, mark this database as current. Thin: every decision is
 * `BucketOwnership`'s. See plan/12-STAGING-AND-DISASTER-RECOVERY.md B4–B6.
 */
final class OwnershipController
{
    public const ACTION = 'network-media-offload-ownership';
    private const NONCE_ACTION = 'network_media_offload_ownership';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly BucketStateRepository $bucketStates = new BucketStateRepository()
    ) {
    }

    public function register(): void
    {
        add_action('network_admin_edit_' . self::ACTION, [$this, 'handle']);
        add_action('network_admin_notices', [$this, 'renderNotices']);
        add_action('admin_notices', [$this, 'renderNotices']);
    }

    /**
     * Everything the section shows. Reads every bucket's marker first, so
     * the states shown are this moment's, not the last cron check's.
     *
     * @return array<string, mixed>
     */
    public static function viewData(): array
    {
        $ownership = BucketOwnership::instance();
        $ownership->checkAll();
        $install = $ownership->installState();
        $states = (new BucketStateRepository())->all();
        $buckets = [];

        foreach ($ownership->knownBuckets() as $bucket) {
            $row = $states[$bucket] ?? null;
            $state = $ownership->state($bucket);

            $buckets[] = [
                'name' => $bucket,
                'state' => $state,
                'behindSince' => $row?->behindSince,
                'auditStartedAt' => $row?->auditStartedAt,
                'conflictLabel' => $row?->conflictLabel,
                'markerWrittenAt' => $row?->markerWrittenAt,
                'markerLostAt' => $row?->markerLostAt,
                'canMarkCurrent' => $state === BucketOwnership::BEHIND && $ownership->auditFinishedSinceBehind($bucket),
            ];
        }

        $owner = (new NetworkSettingsRepository())->get()->ownerFingerprint;
        $recentOther = in_array($install, [BucketOwnership::COPY, BucketOwnership::OWNER], true) ? $ownership->recentOtherOwner() : null;

        return [
            'install' => $install,
            'installShortId' => InstallFingerprint::shortId($ownership->fingerprint()),
            'ownerShortId' => $owner !== '' ? InstallFingerprint::shortId($owner) : '',
            'installIdSet' => InstallFingerprint::installId() !== null,
            'installIdConstant' => InstallFingerprint::INSTALL_ID_CONSTANT,
            'label' => $ownership->label(),
            'networkDomain' => $ownership->networkDomain(),
            'buckets' => $buckets,
            'hasConflict' => in_array(BucketOwnership::CONFLICT, array_column($buckets, 'state'), true),
            'recentOtherLabel' => $recentOther?->label,
            'recentOtherWrittenAt' => $recentOther?->writtenAt,
            'actionUrl' => network_admin_url('edit.php?action=' . self::ACTION),
            'nonceAction' => self::NONCE_ACTION,
            'message' => self::takeMessage(),
        ];
    }

    public function handle(): void
    {
        if (! current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'network-media-offload'));
        }

        check_admin_referer(self::NONCE_ACTION);

        $ownership = BucketOwnership::instance();
        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));

        $error = match ($operation) {
            'claim' => $ownership->claim(),
            'take_over' => $ownership->takeOver(sanitize_text_field(wp_unslash((string) ($_POST['confirm_domain'] ?? '')))),
            'mark_current' => $ownership->markCurrent(sanitize_text_field(wp_unslash((string) ($_POST['bucket'] ?? '')))),
            default => __('Unknown action.', 'network-media-offload'),
        };

        set_site_transient(self::messageKey(), ['error' => $error !== null, 'text' => $error ?? __('Done.', 'network-media-offload')], MINUTE_IN_SECONDS * 5);

        wp_safe_redirect(add_query_arg(['page' => NetworkSettingsController::PAGE_SLUG], network_admin_url('admin.php')) . '#nmo-ownership');
        exit;
    }

    /**
     * From the database alone, on every admin page: no bucket call. A copy
     * is told to every site admin (uploads there stay on the server); the
     * rest only concerns network admins.
     */
    public function renderNotices(): void
    {
        $isNetworkAdmin = current_user_can('manage_network_options');

        if (! $isNetworkAdmin && ! current_user_can('manage_options')) {
            return;
        }

        $settings = $this->networkSettings->get();

        if (! $settings->hasCredentials()) {
            return;
        }

        // The network screen shows this moment's states, so its notices
        // must too: read the markers first there (notices render before
        // the page itself).
        if ($isNetworkAdmin && is_network_admin() && ($_GET['page'] ?? '') === NetworkSettingsController::PAGE_SLUG) {
            BucketOwnership::instance()->checkAll();
        }

        $install = BucketOwnership::instance()->installState();
        $link = $isNetworkAdmin
            ? ' <a href="' . esc_url(network_admin_url('admin.php?page=' . NetworkSettingsController::PAGE_SLUG . '#nmo-ownership')) . '">' . esc_html__('Open the Network Media Offload network screen', 'network-media-offload') . '</a>'
            : '';

        if ($install === BucketOwnership::COPY) {
            self::notice('warning', __('Network Media Offload: this site is running on a copy of the live database (staging, a local copy, or a backup restored on another server). Media is shown from the buckets, but nothing is uploaded to them or deleted from them here, and new uploads stay on this server.', 'network-media-offload'), $link);

            return;
        }

        if (! $isNetworkAdmin) {
            return;
        }

        if ($install === BucketOwnership::UNCLAIMED) {
            self::notice('warning', __('Network Media Offload: nothing is uploaded to the buckets or deleted from them until a network admin claims them for this install. Do this on the live site only.', 'network-media-offload'), $link);

            return;
        }

        foreach ($this->bucketStates->all() as $bucket => $row) {
            if ($row->conflictLabel !== null) {
                self::notice('error', sprintf(
                    /* translators: 1: bucket name, 2: the other install's domain and server */
                    __('Network Media Offload: the bucket "%1$s" is owned by another install (%2$s), so this one changes nothing in it.', 'network-media-offload'),
                    $bucket,
                    $row->conflictLabel
                ), $link);
            } elseif ($row->behindSince !== null) {
                self::notice('warning', sprintf(
                    /* translators: 1: bucket name, 2: date and time */
                    __('Network Media Offload: this database is older than the bucket "%1$s" (found %2$s). Uploads still go to the bucket, but deletes, backups and restores wait until you run "Audit all sites using this bucket" and then "Mark this database as current".', 'network-media-offload'),
                    $bucket,
                    $row->behindSince
                ), $link);
            }

            if ($row->markerLostAt !== null) {
                self::notice('warning', sprintf(
                    /* translators: %s: bucket name */
                    __('Network Media Offload: the bucket "%s" no longer holds files it held before. If it was emptied or re-created, run "Audit all sites using this bucket" to copy every file back from the backup.', 'network-media-offload'),
                    $bucket
                ), $link);
            }
        }
    }

    private static function notice(string $type, string $text, string $linkHtml): void
    {
        printf('<div class="notice notice-%s"><p>%s%s</p></div>', esc_attr($type), esc_html($text), $linkHtml); // $linkHtml is escaped where built.
    }

    private static function messageKey(): string
    {
        return 'network_media_offload_ownership_message_' . get_current_user_id();
    }

    /**
     * @return array{error: bool, text: string}|null
     */
    private static function takeMessage(): ?array
    {
        $message = get_site_transient(self::messageKey());
        delete_site_transient(self::messageKey());

        return is_array($message) ? $message : null;
    }
}
