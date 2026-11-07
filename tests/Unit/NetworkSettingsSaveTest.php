<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Persistence\NetworkSettingsRepository;
use NetworkMediaOffload\Persistence\SiteSettingsRepository;
use NetworkMediaOffload\Support\Secrets;
use NetworkMediaOffload\Tests\Fakes\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * plan/07-OPEN-QUESTIONS.md #56: H1 (stored credentials survive a save
 * when they can't be decrypted) and M3 (a failed write is reported).
 */
final class NetworkSettingsSaveTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        global $__nmo_test_network_options;

        $__nmo_test_network_options = [];
        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    public function test_blank_credential_fields_keep_the_stored_ciphertext_even_if_it_cannot_be_decrypted(): void
    {
        // Encrypted under a key that no longer exists, e.g. after the key
        // option was lost: get() can only return '' for it.
        $this->wpdb->row = $this->row('undecryptable-access', 'undecryptable-secret');
        $this->assertSame('', (new NetworkSettingsRepository())->get()->accessKey);

        $this->save(null, null);

        $sql = end($this->wpdb->queries);
        $this->assertStringContainsString("'undecryptable-access'", $sql);
        $this->assertStringContainsString("'undecryptable-secret'", $sql);
    }

    public function test_a_new_credential_replaces_only_its_own_field(): void
    {
        $this->wpdb->row = $this->row('stored-access', 'stored-secret');

        $this->save('new-access', null);

        $args = $this->wpdb->prepareArgs;
        $this->assertSame('new-access', Secrets::decrypt($args[3]));
        $this->assertSame('stored-secret', $args[4]);
    }

    public function test_a_rejected_write_is_reported(): void
    {
        $this->wpdb->row = $this->row('a', 'b');
        $this->wpdb->queryReturn = false;

        $this->assertFalse($this->save(null, null));
        $this->assertFalse((new SiteSettingsRepository())->saveSiteAdminSettings(3, 'keep_permanently', true, false));
        $this->assertFalse((new SiteSettingsRepository())->saveDedicatedBucket(3, 'bucket', null));
    }

    public function test_a_successful_write_is_reported(): void
    {
        $this->assertTrue($this->save('k', 's'));
    }

    private function save(?string $accessKey, ?string $secretKey): bool
    {
        return (new NetworkSettingsRepository())->save('nyc3', $accessKey, $secretKey, 'shared', 'bucket', null, false, false, '', 30, null);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $accessKey, string $secretKey): array
    {
        return [
            'region' => 'nyc3',
            'access_key' => $accessKey,
            'secret_key' => $secretKey,
            'bucket_mode' => 'shared',
            'shared_bucket_name' => 'bucket',
            'shared_delivery_domain' => null,
            'delete_remote_on_attachment_delete' => 0,
            'remove_data_on_uninstall' => 0,
            'backup_bucket_name' => '',
            'backup_retention_days' => 30,
            'backup_scheduled_hour' => null,
            'updated_at' => null,
            'owner_fingerprint' => '',
        ];
    }
}
