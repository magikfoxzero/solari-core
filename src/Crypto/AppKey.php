<?php

namespace NewSolari\Core\Crypto;

/**
 * APP_KEY as key material: its bytes, read by one rule; a key derived from them for one purpose; an
 * HMAC under such a key. The first piece of core's crypto layer (verification/PLAN.md 7.2 step 2:
 * hash/HMAC); new code takes APP_KEY's bytes from here (docs/DEVELOPMENT-RULES.md R2, the rule of two).
 *
 * It replaces three copies (REVIEW-CBOM M1, 2026-12-22), and every value they stored still matches or
 * decrypts (pinned in each module's tests with outputs the copies computed):
 *  - modules/files/backend/src/FilesPlugin.php fingerprintKey() and fingerprint(): APP_KEY's bytes
 *    ('base64:' decoded without strict mode), HKDF-SHA-256 to 32 bytes with an info label, refused
 *    without APP_KEY, then HMAC-SHA-256 (file_hash, CBOM-F9);
 *  - modules/identity/backend/src/Support/LogPseudonym.php key() and of(): the same construction,
 *    'base64:' decoded in strict mode (CBOM-F13): the copies already disagreed on a key such as
 *    'base64:QUJD!', which identity refused and files took;
 *  - modules/notes/backend/src/Support/NoteCipher.php masterKey()'s APP_KEY branch: the bytes, as
 *    the note master key (raw, no derivation: CBOM-F2 keeps that open).
 *
 * Still their own readers of app.key: blocknotes' BlockNotePlugin::signingSecret() and
 * ChainAnchors::secret() (a dedicated key first, 'base64:' decoded in strict mode, a minimum length),
 * and two that take the setting's text itself, not its bytes: AuthenticationMiddleware (the MAC of the
 * JWKS disk cache) and bottles' CrisisDetectionService (the salt of the hashes it logs).
 *
 * The rule is Laravel's encrypter's (Illuminate\Encryption\EncryptionServiceProvider::parseKey():
 * after 'base64:', base64_decode() without strict mode; any other text is its own bytes), not a
 * stricter one: every key derived here comes from the bytes the encrypter uses, so a deployment's
 * APP_KEY either works for all of them or the encrypter itself refuses it. A stricter reading adds
 * no secrecy (both are a function of the same text; for the keys `artisan key:generate` and
 * docker/bin/init-secrets.py write they agree) and only makes a key the app runs with fail here.
 * AppKeyTest compares the two readings on edge cases and random keys, so a Laravel upgrade that
 * changes its reading fails that test.
 */
final class AppKey
{
    private const BASE64_PREFIX = 'base64:';

    /**
     * APP_KEY's bytes as Laravel's encrypter reads them; null when APP_KEY is not set, not a
     * string, or gives no bytes ('', 'base64:' and nothing after it).
     */
    public static function bytes(): ?string
    {
        $key = config('app.key'); // an env value: unset is null
        if (! is_string($key)) {
            return null;
        }
        $bytes = str_starts_with($key, self::BASE64_PREFIX) ? base64_decode(substr($key, strlen(self::BASE64_PREFIX))) : $key;

        return $bytes === '' ? null : $bytes;
    }

    /**
     * A 32-byte key for one purpose: HKDF-SHA-256 (RFC 5869, no salt) of bytes(), its info the
     * purpose label (a name and a version, and whatever else the key is bound to: files add the
     * partition id). Never APP_KEY itself, and no two labels share a key.
     *
     * @throws \InvalidArgumentException when $info is '' (a key for no stated purpose)
     * @throws \RuntimeException when APP_KEY gives no bytes (bytes() is null): nothing is derived
     *                           from an empty key. A key's length is the encrypter's to check: it
     *                           takes 32 bytes only, so no app runs with another
     */
    public static function derive(string $info): string
    {
        if ($info === '') {
            throw new \InvalidArgumentException('A key derived from APP_KEY needs a purpose label');
        }
        $bytes = self::bytes();
        if ($bytes === null) {
            throw new \RuntimeException('APP_KEY is not set: no key can be derived from it');
        }

        return hash_hkdf('sha256', $bytes, 32, $info);
    }

    /**
     * HMAC-SHA-256 of $input under derive($info), as 64 hex digits.
     *
     * @throws \InvalidArgumentException when $info is ''
     * @throws \RuntimeException when APP_KEY gives no bytes
     */
    public static function mac(string $info, string $input): string
    {
        return hash_hmac('sha256', $input, self::derive($info));
    }
}
