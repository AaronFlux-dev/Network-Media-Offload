<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Admin\NewSiteNotice;
use NetworkMediaOffload\Support\OffloadLocationMeta;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real uninstall.php against FakeWpdb and records the
 * per-site WordPress calls it makes, so what "Remove all plugin data"
 * removes is checked without a database.
 */
final class UninstallTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        global $__nmo_test_uninstall_calls;

        $__nmo_test_uninstall_calls = [];
        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;

        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'network-media-offload/network-media-offload.php');
        }
    }

    /**
     * Cron events on every site, cleared before anything else
     * (plan/07-OPEN-QUESTIONS.md #59, #61). Site 1 is the current site.
     *
     * @return array<int, array<int, mixed>>
     */
    private static function cronCleared(): array
    {
        $hooks = ['network_media_offload_dispatch_queue', 'network_media_offload_backup_sweep', 'network_media_offload_owner_check'];
        $clear = array_map(static fn (string $hook): array => ['wp_clear_scheduled_hook', $hook], $hooks);

        return [...$clear, ['switch_to_blog', 2], ...$clear, ['restore_current_blog']];
    }

    public function test_nothing_is_removed_unless_the_setting_is_on_but_cron_is_cleared_on_every_site(): void
    {
        global $__nmo_test_uninstall_calls;

        $this->wpdb->row = $this->settingsRow(false);

        require dirname(__DIR__, 2) . '/uninstall.php';

        $this->assertSame([], $this->wpdb->queries);
        $this->assertSame(self::cronCleared(), $__nmo_test_uninstall_calls);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_the_wp_config_constant_removes_data_when_the_setting_is_off(): void
    {
        $this->wpdb->row = $this->settingsRow(false);
        define('NETWORK_MEDIA_OFFLOAD_REMOVE_DATA_ON_UNINSTALL', true);

        require dirname(__DIR__, 2) . '/uninstall.php';

        $this->assertSame(7, substr_count(implode("\n", $this->wpdb->queries), 'DROP TABLE IF EXISTS'));
    }

    public function test_every_site_loses_its_notice_flag_location_meta_and_transients(): void
    {
        global $__nmo_test_uninstall_calls;

        $this->wpdb->row = $this->settingsRow(true);

        require dirname(__DIR__, 2) . '/uninstall.php';

        $this->assertSame(self::cronCleared(), array_slice($__nmo_test_uninstall_calls, 0, 8));
        $this->assertSame([
            ['switch_to_blog', 1],
            ['delete_option', NewSiteNotice::OPTION],
            ['delete_post_meta_by_key', OffloadLocationMeta::META_KEY],
            ['restore_current_blog'],
            ['switch_to_blog', 2],
            ['delete_option', NewSiteNotice::OPTION],
            ['delete_post_meta_by_key', OffloadLocationMeta::META_KEY],
            ['restore_current_blog'],
        ], array_slice($__nmo_test_uninstall_calls, 8));

        $perSite = array_values(array_filter(
            $this->wpdb->queries,
            static fn (string $q): bool => str_contains($q, 'wp_options')
        ));
        $this->assertCount(2, $perSite);
        $this->assertStringContainsString('\_transient\_network\_media\_offload\_%', $perSite[0]);
        $this->assertStringContainsString('\_transient\_timeout\_network\_media\_offload\_%', $perSite[0]);
    }

    public function test_tables_run_state_and_site_transients_are_removed(): void
    {
        $this->wpdb->row = $this->settingsRow(true);

        require dirname(__DIR__, 2) . '/uninstall.php';

        $all = implode("\n", $this->wpdb->queries);
        $this->assertSame(7, substr_count($all, 'DROP TABLE IF EXISTS'));
        $this->assertStringContainsString('network\_media\_offload\_run\_%', $all);
        $this->assertStringContainsString('\_site\_transient\_network\_media\_offload\_%', $all);
        $this->assertStringContainsString('\_site\_transient\_timeout\_network\_media\_offload\_%', $all);
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsRow(bool $removeData): array
    {
        return [
            'region' => 'nyc3',
            'access_key' => '',
            'secret_key' => '',
            'bucket_mode' => 'shared',
            'shared_bucket_name' => '',
            'shared_delivery_domain' => null,
            'delete_remote_on_attachment_delete' => 0,
            'remove_data_on_uninstall' => $removeData ? 1 : 0,
            'backup_bucket_name' => '',
            'backup_retention_days' => 30,
            'backup_scheduled_hour' => null,
            'updated_at' => null,
            'owner_fingerprint' => '',
        ];
    }
}
