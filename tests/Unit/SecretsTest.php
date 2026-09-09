<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Support\Secrets;
use PHPUnit\Framework\TestCase;

final class SecretsTest extends TestCase
{
    protected function setUp(): void
    {
        global $__nmo_test_network_options;

        $__nmo_test_network_options = [];
    }

    public function test_encrypt_then_decrypt_round_trips_to_the_original_value(): void
    {
        if (! Secrets::isAvailable()) {
            $this->markTestSkipped('openssl extension (with AES-256-GCM) not available in this PHP binary.');
        }

        $plaintext = 'DOACCESSKEY1234567890';

        $decrypted = Secrets::decrypt(Secrets::encrypt($plaintext));

        $this->assertSame($plaintext, $decrypted);
    }

    public function test_two_encryptions_of_the_same_value_produce_different_ciphertext(): void
    {
        if (! Secrets::isAvailable()) {
            $this->markTestSkipped('openssl extension (with AES-256-GCM) not available in this PHP binary.');
        }

        $first = Secrets::encrypt('the-same-secret');
        $second = Secrets::encrypt('the-same-secret');

        $this->assertNotSame($first, $second);
    }

    public function test_decrypt_returns_null_for_a_corrupt_value_instead_of_throwing(): void
    {
        if (! Secrets::isAvailable()) {
            $this->markTestSkipped('openssl extension (with AES-256-GCM) not available in this PHP binary.');
        }

        $this->assertNull(Secrets::decrypt('not-a-real-encrypted-value'));
    }

    public function test_mask_never_reveals_more_than_the_last_four_characters(): void
    {
        $this->assertSame('••••cd12', Secrets::mask('AKIAABCDEFGHcd12'));
    }

    public function test_mask_fully_masks_short_values(): void
    {
        $this->assertSame('•••', Secrets::mask('abc'));
    }

    public function test_mask_of_empty_string_is_empty(): void
    {
        $this->assertSame('', Secrets::mask(''));
    }
}
