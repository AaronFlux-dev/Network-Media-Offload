<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Encrypts/decrypts and masks the DigitalOcean Spaces credentials.
 *
 * Uses a dedicated random key (generated once, stored as a network
 * option) with OpenSSL's AES-256-GCM (authenticated encryption) — not
 * derived from wp_salt(), so decryption keeps working even if
 * WordPress salts are rotated or the site is migrated without carrying
 * wp-config.php's salts along. See plan/07-OPEN-QUESTIONS.md #8.
 *
 * This used to be sodium_crypto_secretbox. Switched to OpenSSL per
 * plan/07-OPEN-QUESTIONS.md #29 — the audit finding that a missing
 * sodium extension made the entire plugin inert, not degraded, was
 * judged not worth carrying two parallel encryption schemes to fix;
 * OpenSSL is effectively universal on real PHP installs, so this
 * removes the failure mode outright instead of working around it.
 * Schema::migrate() handles the one-time re-encryption of anything
 * already stored under the old scheme.
 */
final class Secrets
{
    // Public: uninstall.php needs this to clean up the option when the
    // network admin has opted in to removing all plugin data. Also
    // reused directly by Schema's one-time sodium->openssl migration —
    // the same key bytes work for either cipher, so there was no
    // reason to generate a second one.
    public const KEY_OPTION = 'network_media_offload_secret_key';

    private const CIPHER = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    public static function isAvailable(): bool
    {
        return function_exists('openssl_encrypt')
            && function_exists('openssl_decrypt')
            && in_array(self::CIPHER, openssl_get_cipher_methods(), true);
    }

    /**
     * @throws \RuntimeException if OpenSSL (with AES-256-GCM) isn't available.
     */
    public static function encrypt(string $plaintext): string
    {
        self::guardAvailable();

        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES);

        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Returns null (never throws on bad input) if the stored value
     * can't be decrypted — a corrupt or tampered value is treated as
     * "unknown," per Safety Rule #10, not as an exception to surface
     * as a fatal error.
     *
     * @throws \RuntimeException if OpenSSL (with AES-256-GCM) isn't available.
     */
    public static function decrypt(string $stored): ?string
    {
        self::guardAvailable();

        if ($stored === '') {
            return null;
        }

        $raw = base64_decode($stored, true);

        if ($raw === false || strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            return null;
        }

        $iv = substr($raw, 0, self::IV_BYTES);
        $tag = substr($raw, self::IV_BYTES, self::TAG_BYTES);
        $ciphertext = substr($raw, self::IV_BYTES + self::TAG_BYTES);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        return $plaintext === false ? null : $plaintext;
    }

    /**
     * A display-safe form of a secret: last 4 characters only, or
     * fully masked if shorter than that. Never returns enough of the
     * original value to reconstruct it.
     */
    public static function mask(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        if (strlen($plaintext) <= 4) {
            return str_repeat('•', strlen($plaintext));
        }

        return '••••' . substr($plaintext, -4);
    }

    private static function guardAvailable(): void
    {
        if (! self::isAvailable()) {
            throw new \RuntimeException(
                'The OpenSSL PHP extension (with AES-256-GCM support) is required to store DigitalOcean Spaces credentials securely, and is not available on this server.'
            );
        }
    }

    private static function key(): string
    {
        $stored = get_network_option(null, self::KEY_OPTION, '');

        if (is_string($stored) && $stored !== '') {
            $key = base64_decode($stored, true);

            if ($key !== false && strlen($key) === self::KEY_BYTES) {
                return $key;
            }
        }

        // add_network_option() only actually writes if the option
        // doesn't already exist — unlike update_network_option(),
        // which always succeeds and would let two concurrent
        // first-ever callers each silently overwrite the other's key,
        // leaving whichever one encrypted first using a key nothing
        // could ever decrypt with again. Re-reading afterward (rather
        // than trusting the locally-generated key) means every
        // concurrent caller ends up using the one key that actually
        // won, whether it generated that key itself or not. See
        // plan/07-OPEN-QUESTIONS.md #38.
        $generated = random_bytes(self::KEY_BYTES);
        add_network_option(null, self::KEY_OPTION, base64_encode($generated));

        $stored = get_network_option(null, self::KEY_OPTION, '');
        $key = is_string($stored) ? base64_decode($stored, true) : false;

        return $key !== false && strlen($key) === self::KEY_BYTES ? $key : $generated;
    }
}
