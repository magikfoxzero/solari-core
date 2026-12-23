<?php

namespace NewSolari\Core\Tests\Unit\Crypto;

use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Encryption\MissingAppKeyException;
use NewSolari\Core\Crypto\AppKey;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * core's one reader of APP_KEY's bytes (NewSolari\Core\Crypto\AppKey; REVIEW-CBOM M1, the rule of two:
 * it replaces files' fingerprint key, identity's log-pseudonym key and NoteCipher's APP_KEY branch).
 *
 * Its reading is Laravel's encrypter's, checked against Laravel's own code
 * (EncryptionServiceProvider::parseKey(), called by reflection: it is the oracle here, not the code
 * under test) on edge cases and on seeded random keys, and against the encrypter's key. derive() is
 * HKDF-SHA-256 (RFC 5869, no salt, 32 bytes) under a purpose label, checked against an HKDF written
 * here from HMAC-SHA-256 (itself checked on RFC 5869's test case A.3); mac() is HMAC-SHA-256 under it.
 * Without APP_KEY's bytes nothing is derived, and a key needs a label.
 */
class AppKeyTest extends TestCase
{
    private const LABEL = 'solari.core.app-key-test.v1';

    /** @return array<string, string> keys on which a strict and a lax base64 reading differ, and others */
    private static function edgeKeys(): array
    {
        $bytes = str_repeat("\x5a\x01\xff", 10).'!?';

        return [
            'base64 of 32 bytes' => 'base64:'.base64_encode($bytes),
            'raw text of 32 bytes' => str_repeat('r', 32),
            'base64 with a character base64 has not' => 'base64:'.base64_encode($bytes).'!',
            'base64:QUJD!' => 'base64:QUJD!',
            'base64 without its padding' => 'base64:QUI',
            'base64 with too much padding' => 'base64:QUJD====',
            'base64 with spaces and a newline' => "base64:QU JD\nRA==",
            'base64 of nothing but junk' => 'base64:!!!!',
            "'base64:' alone" => 'base64:',
            "'base64:' twice" => 'base64:base64:QUJD',
            "'base64:' not at the start" => 'xbase64:QUJD',
            "'BASE64:' in capitals" => 'BASE64:QUJD',
            'multibyte text' => 'clé-secrète-ünïcödé-32-bytes...',
        ];
    }

    #[Test]
    public function test_the_bytes_are_app_keys_bytes_as_laravels_encrypter_reads_them(): void
    {
        foreach (self::edgeKeys() as $case => $key) {
            $this->assertSame(self::laravelsReading($key), self::bytesOf($key), $case);
        }
        // non-vacuous: the cases include ones a strict reading refuses and Laravel's takes
        $this->assertFalse(base64_decode('QUJD!', true));
        $this->assertSame('ABC', self::bytesOf('base64:QUJD!'));
        $this->assertNull(self::bytesOf('base64:!!!!'), 'junk only: no bytes, as for an empty key');
    }

    #[Test]
    public function test_the_bytes_agree_with_laravels_reading_on_random_keys(): void
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=!-_.: '."\n";
        mt_srand(20261222);
        for ($i = 0; $i < 400; $i++) {
            $text = '';
            for ($n = mt_rand(0, 60); $n > 0; $n--) {
                $text .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
            }
            $key = (mt_rand(0, 3) > 0 ? 'base64:' : '').$text;
            $this->assertSame(self::laravelsReading($key), self::bytesOf($key), 'key '.json_encode($key));
        }
    }

    #[Test]
    public function test_the_bytes_are_the_key_laravels_encrypter_uses(): void
    {
        foreach (['base64:'.base64_encode(random_bytes(32)), 'base64:'.base64_encode(random_bytes(32)).'!', str_repeat('e', 32)] as $key) {
            config(['app.key' => $key]);
            $this->app->forgetInstance('encrypter');

            $this->assertSame($this->app->make('encrypter')->getKey(), AppKey::bytes(), json_encode($key));
        }
    }

    #[Test]
    public function test_without_app_keys_bytes_nothing_is_derived(): void
    {
        $stringable = new class
        {
            public function __toString(): string
            {
                return str_repeat('s', 32);
            }
        };
        foreach (['unset' => null, 'empty' => '', 'a number' => 42, 'a Stringable' => $stringable, "'base64:' alone" => 'base64:', 'base64 of junk only' => 'base64:!!!!'] as $case => $key) {
            config(['app.key' => $key]);
            $this->assertNull(AppKey::bytes(), $case);
            foreach (['derive' => fn () => AppKey::derive(self::LABEL), 'mac' => fn () => AppKey::mac(self::LABEL, 'x')] as $what => $call) {
                $refused = null;
                try {
                    $call();
                } catch (\RuntimeException $e) {
                    $refused = [get_class($e), $e->getMessage()];
                }
                $this->assertSame([\RuntimeException::class, 'APP_KEY is not set: no key can be derived from it'], $refused, "{$what}, APP_KEY {$case}");
            }
        }
    }

    #[Test]
    public function test_derive_is_hkdf_sha256_of_the_bytes_under_the_label(): void
    {
        // the reference HKDF, checked first on RFC 5869 A.3 (SHA-256, no salt, no info, 42 bytes)
        $this->assertSame('8da4e775a563c18f715f802a063c5a31b8a11f5c5ee1879ec3454e5f3c738d2d9d201395faa4b61a96c8',
            bin2hex(self::hkdf(str_repeat("\x0b", 22), '', 42)));

        $bytes = random_bytes(32);
        config(['app.key' => 'base64:'.base64_encode($bytes)]);
        $key = AppKey::derive(self::LABEL);

        $this->assertSame(self::hkdf($bytes, self::LABEL, 32), $key);
        $this->assertSame(32, strlen($key));
        $this->assertNotSame($bytes, $key, 'never APP_KEY itself');
        $this->assertNotSame($key, AppKey::derive(self::LABEL.'x'), 'another label, another key');
        $this->assertSame($key, AppKey::derive(self::LABEL), 'the same label, the same key');

        config(['app.key' => str_repeat('r', 32)]);
        $this->assertSame(self::hkdf(str_repeat('r', 32), self::LABEL, 32), AppKey::derive(self::LABEL), 'a raw APP_KEY: its own bytes');
    }

    #[Test]
    public function test_mac_is_hmac_sha256_under_the_derived_key(): void
    {
        $bytes = random_bytes(32);
        config(['app.key' => 'base64:'.base64_encode($bytes)]);

        $mac = AppKey::mac(self::LABEL, 'someone@example.test');
        $this->assertSame(hash_hmac('sha256', 'someone@example.test', self::hkdf($bytes, self::LABEL, 32)), $mac);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $mac);
        $this->assertNotSame($mac, AppKey::mac(self::LABEL, 'someone@example.tesT'));
        $this->assertNotSame($mac, AppKey::mac(self::LABEL.'x', 'someone@example.test'));
        $this->assertNotSame(hash_hmac('sha256', 'someone@example.test', $bytes), $mac, 'not under APP_KEY itself');
    }

    #[Test]
    public function test_a_key_needs_a_purpose_label(): void
    {
        config(['app.key' => str_repeat('r', 32)]);
        foreach (['derive' => fn () => AppKey::derive(''), 'mac' => fn () => AppKey::mac('', 'x')] as $what => $call) {
            $refused = null;
            try {
                $call();
            } catch (\InvalidArgumentException $e) {
                $refused = $e->getMessage();
            }
            $this->assertSame('A key derived from APP_KEY needs a purpose label', $refused, $what);
        }
    }

    private static function bytesOf(string $key): ?string
    {
        config(['app.key' => $key]);

        return AppKey::bytes();
    }

    /** Laravel's reading of $key (null where it has no key: empty, or no bytes after 'base64:'). */
    private static function laravelsReading(string $key): ?string
    {
        $provider = new EncryptionServiceProvider(app());
        $parse = new \ReflectionMethod($provider, 'parseKey');
        try {
            $bytes = $parse->invoke($provider, ['key' => $key]);
        } catch (MissingAppKeyException) {
            return null;
        }

        return $bytes === '' ? null : $bytes;
    }

    /** HKDF (RFC 5869) with SHA-256 and no salt, from HMAC-SHA-256: extract, then expand to $length bytes. */
    private static function hkdf(string $ikm, string $info, int $length): string
    {
        $prk = hash_hmac('sha256', $ikm, str_repeat("\0", 32), true);
        $okm = '';
        $block = '';
        for ($i = 1; strlen($okm) < $length; $i++) {
            $block = hash_hmac('sha256', $block.$info.chr($i), $prk, true);
            $okm .= $block;
        }

        return substr($okm, 0, $length);
    }
}
