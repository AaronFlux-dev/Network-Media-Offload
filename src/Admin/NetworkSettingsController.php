<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Admin;

use NetworkMediaOffload\Persistence\MediaObjectFileRepository;
use NetworkMediaOffload\Persistence\NetworkSettings;
use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Services\BackupRestoreService;
use NetworkMediaOffload\Services\BackupSweepService;
use NetworkMediaOffload\Services\BucketOwnership;
use NetworkMediaOffload\Services\NetworkAuditService;
use NetworkMediaOffload\Services\QueueDrainService;
use NetworkMediaOffload\Services\TestConnectionService;
use NetworkMediaOffload\Storage\SpacesEndpoint;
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
    private const BACKUP_NONCE_ACTION = 'network_media_offload_backup';
    private const RESTORE_NONCE_ACTION = 'network_media_offload_restore';
    private const NETWORK_AUDIT_NONCE_ACTION = 'network_media_offload_network_audit';

    public function __construct(
        private readonly NetworkSettingsRepository $networkSettings = new NetworkSettingsRepository(),
        private readonly SiteSettingsRepository $siteSettings = new SiteSettingsRepository(),
        private readonly TestConnectionService $testConnectionService = new TestConnectionService(),
        private readonly QueueDrainService $queueDrainService = new QueueDrainService(),
        private readonly BackupSweepService $backupSweepService = new BackupSweepService(),
        private readonly BackupRestoreService $backupRestoreService = new BackupRestoreService(),
        private readonly MediaObjectFileRepository $objectFiles = new MediaObjectFileRepository(),
        private readonly NetworkAuditService $networkAuditService = new NetworkAuditService()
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
        add_action('wp_ajax_network_media_offload_start_backup', [$this, 'handleStartBackup']);
        add_action('wp_ajax_network_media_offload_tick_backup', [$this, 'handleTickBackup']);
        add_action('wp_ajax_network_media_offload_stop_backup', [$this, 'handleStopBackup']);
        add_action('wp_ajax_network_media_offload_preview_restore', [$this, 'handlePreviewRestore']);
        add_action('wp_ajax_network_media_offload_start_restore', [$this, 'handleStartRestore']);
        add_action('wp_ajax_network_media_offload_tick_restore', [$this, 'handleTickRestore']);
        add_action('wp_ajax_network_media_offload_stop_restore', [$this, 'handleStopRestore']);
        add_action('wp_ajax_network_media_offload_start_network_audit', [$this, 'handleStartNetworkAudit']);
        add_action('wp_ajax_network_media_offload_tick_network_audit', [$this, 'handleTickNetworkAudit']);
        add_action('wp_ajax_network_media_offload_stop_network_audit', [$this, 'handleStopNetworkAudit']);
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
            'backupNonce' => wp_create_nonce(self::BACKUP_NONCE_ACTION),
            'restoreNonce' => wp_create_nonce(self::RESTORE_NONCE_ACTION),
            'networkAuditNonce' => wp_create_nonce(self::NETWORK_AUDIT_NONCE_ACTION),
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
                'retrying' => __('The connection dropped. Trying again…', 'network-media-offload'),
                'backupTitle' => __('Back up now', 'network-media-offload'),
                'backupProgress' => __('Copied %1$d new file(s) and archived %2$d removed file(s) so far. %3$d could not be copied and will be retried on the next backup.', 'network-media-offload'),
                'backupStopped' => __('Stopped watching. The backup keeps running in the background until it finishes.', 'network-media-offload'),
                'restoreTitle' => __('Restore from backup', 'network-media-offload'),
                'restorePickBoth' => __('Choose a bucket and a backup to restore to first.', 'network-media-offload'),
                'restoreNothing' => __('This bucket already matches that backup. Nothing to restore.', 'network-media-offload'),
                /* translators: 1: bucket name, 2: backup date, 3: files to bring back, 4: files to remove */
                'restoreConfirm' => __("Restore the bucket \"%1\$s\" to how it was at %2\$s?\n\n%3\$d file(s) will be put back and %4\$d file(s) added since then will be removed from the bucket. Removed files are kept in the backup's archive for the retention period, not deleted outright.\n\nThis restores the bucket only. Run it BEFORE restoring your site's database backup for the same point in time. This plugin's records are stored in that database, so restoring the database first leaves this restore nothing to work from.", 'network-media-offload'),
                'restoreProgress' => __('Put back %1$d file(s) and removed %2$d file(s). %3$d could not be processed. %4$d left.', 'network-media-offload'),
                'restoreStopped' => __('Restore stopped. Running the same restore again picks up where this one left off.', 'network-media-offload'),
                'networkAuditTitle' => __('Audit all sites using this bucket', 'network-media-offload'),
                'networkAuditProgress' => __('Checked %1$d of %2$d attachment(s). %3$d could not be checked and will be retried.', 'network-media-offload'),
                'networkAuditStopped' => __('Stopped watching. The queued checks keep running in the background until they finish.', 'network-media-offload'),
                'networkAuditDone' => __('Finished. Each site\'s Network Media Offload screen lists anything that still needs attention under "Missing" or "Needs attention".', 'network-media-offload'),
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
            'restorableRuns' => $this->backupRestoreService->restorableRuns(),
            'restorableBuckets' => $this->backupRestoreService->restorableBuckets(),
            'auditableBuckets' => $this->networkAuditService->buckets(),
            'justUpdated' => isset($_GET['updated']),
            'backupCheckError' => $this->takeBackupCheckError(),
            'ownership' => OwnershipController::viewData(),
            'settingsReadOnly' => BucketOwnership::instance()->installState() === BucketOwnership::COPY,
            'domainWarnings' => $this->domainWarnings($settings),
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

        // D3: a copy's storage and backup settings are read-only, so a
        // staging push can never carry changed buckets or credentials
        // onto live (plan/12-STAGING-AND-DISASTER-RECOVERY.md E11).
        if (BucketOwnership::instance()->installState() === BucketOwnership::COPY) {
            $this->redirectWithError(__('Nothing was saved: this is a copy of the live database, and its settings can only be changed on the live site.', 'network-media-offload'));
        }

        $region = sanitize_text_field(wp_unslash($_POST['region'] ?? ''));
        $accessKeyInput = sanitize_text_field(wp_unslash($_POST['access_key'] ?? ''));
        $secretKeyInput = sanitize_text_field(wp_unslash($_POST['secret_key'] ?? ''));
        $bucketMode = ($_POST['bucket_mode'] ?? 'shared') === 'dedicated' ? 'dedicated' : 'shared';
        $sharedBucketName = sanitize_text_field(wp_unslash($_POST['shared_bucket_name'] ?? ''));
        $sharedDeliveryDomain = $this->sanitizeDomain($_POST['shared_delivery_domain'] ?? '');

        // The region goes into the endpoint hostname, so nothing is saved
        // with a malformed one (plan/07-OPEN-QUESTIONS.md #56, M7).
        if ($region !== '' && ! SpacesEndpoint::isValidRegion($region)) {
            $this->redirectWithError(__('Nothing was saved.', 'network-media-offload') . ' ' . TestConnectionService::invalidRegionMessage());
        }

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

        $backupBucketName = sanitize_text_field(wp_unslash($_POST['backup_bucket_name'] ?? ''));
        $backupError = null;

        // A live bucket is never accepted as the backup bucket: it would
        // back nothing up while holding replaced files back from
        // deletion. Backup is left off instead, and the admin told.
        $conflict = TestConnectionService::liveBucketConflictMessage($backupBucketName, $this->liveBucketNames($sharedBucketName));

        if ($conflict !== null) {
            $backupBucketName = '';
            $backupError = $conflict . ' ' . __('Backup was not turned on.', 'network-media-offload');
        }

        $saved = $this->networkSettings->save(
            $region,
            $accessKeyInput !== '' ? $accessKeyInput : null,
            $secretKeyInput !== '' ? $secretKeyInput : null,
            $bucketMode,
            $sharedBucketName,
            $sharedDeliveryDomain,
            $deleteOnDelete,
            $removeDataOnUninstall,
            $backupBucketName,
            $this->backupRetentionDaysFromPost(),
            $this->backupScheduledHourFromPost()
        );

        // A failed write must never read as "Settings saved": turning off
        // "Remove all plugin data" or delete-on-delete that silently
        // didn't stick is the kind of change Safety Rule 8 is about
        // (plan/07-OPEN-QUESTIONS.md #56, M3).
        if (! $saved || ! $this->saveDedicatedBuckets()) {
            $this->redirectWithError(__('Not all of these settings were saved: the database rejected the change. The page below shows what is actually stored. Check the PHP error log, then try again.', 'network-media-offload'));
        }

        // A different backup bucket starts empty, so every file has to be
        // mirrored into it again. Runs made with the old one stop being
        // offered for restore on their own (each run records its bucket).
        if ($backupBucketName !== '' && $backupBucketName !== $current->backupBucketName) {
            $this->objectFiles->clearBackedUp();
        }

        // Checked after saving (so it sees the new region, credentials,
        // and buckets together), never instead of saving: an unreachable
        // backup bucket puts no file at risk — nothing leaves the live
        // bucket without a confirmed backup copy — but it must not go
        // unnoticed. Shown once, on the page this redirects to.
        $backupCheck = $this->testConnectionService->checkSavedBackupBucket();

        if ($backupCheck !== null && ! $backupCheck->success) {
            $backupError = $backupCheck->message . ' ' . __('Backups will fail until this is fixed. Nothing is removed from the live bucket in the meantime.', 'network-media-offload');
        }

        if ($backupError !== null) {
            set_site_transient(self::backupCheckTransientKey(), $backupError, MINUTE_IN_SECONDS * 5);
        }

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
            dedicatedBucketNames: $this->dedicatedBucketNamesFromPost(),
            backupBucketName: sanitize_text_field(wp_unslash($_POST['backup_bucket_name'] ?? ''))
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

    /**
     * Every bucket a live file can be in, as submitted by this form:
     * the shared bucket plus each site's dedicated one (or the saved ones
     * if the form didn't send any).
     *
     * @return array<int, string>
     */
    private function liveBucketNames(string $sharedBucketName): array
    {
        $dedicated = $this->dedicatedBucketNamesFromPost();

        if ($dedicated === null) {
            $dedicated = [];

            foreach ($this->siteSettings->getAllForNetwork() as $site) {
                $dedicated[] = $site->dedicatedBucketName;
            }
        }

        return array_values(array_filter([$sharedBucketName, ...array_values($dedicated)], static fn (string $name) => $name !== ''));
    }

    /**
     * Shows $message once on the settings page, without "Settings saved".
     */
    private function redirectWithError(string $message): never
    {
        set_site_transient(self::backupCheckTransientKey(), $message, MINUTE_IN_SECONDS * 5);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE_SLUG], network_admin_url('admin.php')));
        exit;
    }

    private static function backupCheckTransientKey(): string
    {
        return 'network_media_offload_backup_check_' . get_current_user_id();
    }

    private function takeBackupCheckError(): ?string
    {
        $message = get_site_transient(self::backupCheckTransientKey());
        delete_site_transient(self::backupCheckTransientKey());

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * "Back up now" — same start/tick/stop trio as "Process queue now."
     * See plan/05-ADMIN-UI.md §2.
     */
    public function handleStartBackup(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::BACKUP_NONCE_ACTION);

        $this->sendServiceResult($this->backupSweepService->start(
            sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            $this->optionalTextFromPost('note')
        ));
    }

    public function handleTickBackup(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::BACKUP_NONCE_ACTION);

        BatchAjaxResponses::tick(
            $this->backupSweepService->tick(),
            __('No backup is currently running.', 'network-media-offload')
        );
    }

    public function handleStopBackup(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::BACKUP_NONCE_ACTION);

        wp_send_json_success($this->backupSweepService->stop());
    }

    /**
     * What a restore would change, fetched before the confirmation so it
     * can state real numbers instead of a generic warning.
     */
    public function handlePreviewRestore(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::RESTORE_NONCE_ACTION);

        $this->sendServiceResult($this->backupRestoreService->preview(...$this->restoreTargetFromPost()));
    }

    public function handleStartRestore(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::RESTORE_NONCE_ACTION);

        $this->sendServiceResult($this->backupRestoreService->start(...$this->restoreTargetFromPost()));
    }

    public function handleTickRestore(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::RESTORE_NONCE_ACTION);

        BatchAjaxResponses::tick(
            $this->backupRestoreService->tick(),
            __('No restore is currently running.', 'network-media-offload')
        );
    }

    public function handleStopRestore(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::RESTORE_NONCE_ACTION);

        wp_send_json_success($this->backupRestoreService->stop());
    }

    /**
     * "Audit all sites using this bucket" — same start/tick/stop trio.
     * See plan/12-STAGING-AND-DISASTER-RECOVERY.md A4.
     */
    public function handleStartNetworkAudit(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::NETWORK_AUDIT_NONCE_ACTION);

        $this->sendServiceResult($this->networkAuditService->start(
            sanitize_text_field(wp_unslash((string) ($_POST['bucket'] ?? '')))
        ));
    }

    public function handleTickNetworkAudit(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::NETWORK_AUDIT_NONCE_ACTION);

        BatchAjaxResponses::tick(
            $this->networkAuditService->tick(),
            __('No audit is currently running.', 'network-media-offload')
        );
    }

    public function handleStopNetworkAudit(): void
    {
        AjaxGuard::requireCapability('manage_network_options', self::NETWORK_AUDIT_NONCE_ACTION);

        wp_send_json_success($this->networkAuditService->stop());
    }

    /**
     * The backup/restore/audit services return progress on success or a
     * plain-language reason when they refuse to run.
     *
     * @param array<string, mixed>|string $result
     */
    private function sendServiceResult(array|string $result): void
    {
        if (is_string($result)) {
            wp_send_json_error(['message' => $result]);
        }

        wp_send_json_success($result);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function restoreTargetFromPost(): array
    {
        return [
            sanitize_text_field(wp_unslash((string) ($_POST['bucket'] ?? ''))),
            absint($_POST['run_id'] ?? 0),
        ];
    }

    private function optionalTextFromPost(string $key): ?string
    {
        $value = sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? '')));

        return $value === '' ? null : $value;
    }

    /**
     * At least one day: a retention of zero would prune today's archive
     * the moment it was written.
     */
    private function backupRetentionDaysFromPost(): int
    {
        $days = (int) ($_POST['backup_retention_days'] ?? NetworkSettings::DEFAULT_BACKUP_RETENTION_DAYS);

        return $days >= 1 ? $days : NetworkSettings::DEFAULT_BACKUP_RETENTION_DAYS;
    }

    /**
     * Blank (or anything that isn't an hour 0–23) means no automatic
     * schedule — never a silent fallback to midnight.
     */
    private function backupScheduledHourFromPost(): ?int
    {
        $value = $_POST['backup_scheduled_hour'] ?? '';

        if (! is_string($value) || ! preg_match('/^\d{1,2}$/', trim($value))) {
            return null;
        }

        $hour = (int) trim($value);

        return $hour <= 23 ? $hour : null;
    }

    /**
     * Returns false if any site's row failed to save.
     */
    private function saveDedicatedBuckets(): bool
    {
        $names = $_POST['dedicated_bucket'] ?? null;

        if (! is_array($names)) {
            return true;
        }

        $allSaved = true;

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
            // A blog ID that isn't a real site would only leave an
            // orphan row (plan/07-OPEN-QUESTIONS.md #56, L3).
            if ($blogId <= 0 || ! is_string($bucketName) || get_site($blogId) === null) {
                continue;
            }

            $allSaved = $this->siteSettings->saveDedicatedBucket(
                $blogId,
                sanitize_text_field(wp_unslash($bucketName)),
                $this->sanitizeDomain($domains[$blogId] ?? '')
            ) && $allSaved;
        }

        return $allSaved;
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

    /**
     * E21: staging tools (and the usual manual steps) run a search-replace
     * of the site's domain across the whole database. A delivery domain or
     * bucket name containing a domain from this network would be rewritten
     * with it on the copy, and its image URLs would break there.
     *
     * @return array<int, string>
     */
    private function domainWarnings(NetworkSettings $settings): array
    {
        $values = [$settings->sharedDeliveryDomain, $settings->sharedBucketName, $settings->backupBucketName];

        foreach ($this->siteSettings->getAllForNetwork() as $site) {
            $values[] = $site->dedicatedDeliveryDomain;
            $values[] = $site->dedicatedBucketName;
        }

        $domains = array_unique(array_map(static fn (\WP_Site $site) => strtolower($site->domain), get_sites(['number' => 0])));
        $warnings = [];

        foreach (array_unique(array_filter($values, static fn (?string $value) => $value !== null && $value !== '')) as $value) {
            foreach ($domains as $domain) {
                if ($domain !== '' && str_contains(strtolower($value), $domain)) {
                    $warnings[] = sprintf(
                        /* translators: 1: a delivery domain or bucket name, 2: a site domain */
                        __('"%1$s" contains this network\'s domain "%2$s". A staging copy made with a search-replace of that domain (most staging tools do this) would rewrite it there too, and media would not load on the copy. The live site is not affected.', 'network-media-offload'),
                        $value,
                        $domain
                    );

                    break;
                }
            }
        }

        return $warnings;
    }

    private function sanitizeDomain(mixed $value): ?string
    {
        $value = trim(sanitize_text_field(wp_unslash((string) $value)));

        return $value === '' ? null : $value;
    }
}
