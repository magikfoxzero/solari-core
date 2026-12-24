<?php

declare(strict_types=1);

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use NewSolari\Core\Http\QuantumSafeTls;
use NewSolari\Core\Mail\QuantumSafeMailManager;
use NewSolari\Core\Mail\QuantumSafeMailTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Connections out use quantum-resistant TLS or fail (QuantumSafeTls), with the configuration the containers run with
 * (docker/php/openssl-outbound.cnf), against real local servers: one with the hybrid group, one with TLS 1.3 and a
 * classical group, one with TLS 1.2 and an RSA key exchange, which no group list stops.
 */
class QuantumSafeTlsTest extends TestCase
{
    private const SERVERS = ['hybrid' => ['1.3', 'X25519MLKEM768', 'ECDHE'], 'classical' => ['1.3', 'X25519:P-256', 'ECDHE'], 'tls 1.2' => ['1.2', 'X25519', 'ECDHE'], 'tls 1.2 with RSA' => ['1.2', 'X25519', 'kRSA']];

    /** @var list<resource> */
    private array $servers = [];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/qtls-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 2), $cert);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->dir.'/server.pem', $cert.$pem);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server, 9);
            proc_close($server);
        }
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{string, string, list<string>, bool}> */
    public static function connections(): array
    {
        $cases = [];
        foreach (array_keys(self::SERVERS) as $server) {
            foreach (['https' => ['curl', 'guzzle', 'http', 'http-stream'], 'smtp' => ['smtp'], 'smtps' => ['smtps'], 'redis' => ['redis', 'redis-cache', 'reverb']] as $mode => $kinds) {
                $cases["{$server}: ".implode(', ', $kinds)] = [$server, $mode, $kinds, $server === 'hybrid'];
            }
        }

        return $cases;
    }

    /** @param  list<string>  $kinds */
    #[Test]
    #[DataProvider('connections')]
    public function every_kind_of_connection_needs_a_quantum_resistant_server(string $server, string $mode, array $kinds, bool $accepted): void
    {
        $answer = $this->connect($this->serve($server, $mode), $kinds);

        foreach ($kinds as $kind) {
            // Guzzle's stream handler does not pass PHP's reason on
            $refusal = $kind === 'http-stream' ? 'other: Connection refused' : 'refused: ';
            if ($accepted) {
                $this->assertSame('ok', $answer['out'][$kind], $kind);
            } elseif ($kind === 'reverb') {
                // ReactPHP may see the closed connection before it reads the alert
                $this->assertStringContainsString('failed during TLS handshake', $answer['out'][$kind]);
            } else {
                $this->assertStringStartsWith($refusal, $answer['out'][$kind], $kind);
            }
        }
        // an administrator reads why, once for each of the platform's own clients
        $explained = array_filter($answer['log'], fn (array $line): bool => str_contains($line[0], 'no quantum-resistant encryption') && $line[1] === '127.0.0.1');
        $this->assertCount($accepted ? 0 : count(array_diff($kinds, ['curl', 'guzzle', 'http-stream', 'redis', 'redis-cache', 'reverb'])), $explained);
    }

    #[Test]
    public function a_local_mail_server_without_tls_still_works(): void
    {
        $this->assertSame(['smtp' => 'ok'], $this->connect($this->serve('hybrid', 'smtp-plain'), ['smtp'])['out']);
    }

    /** A server that does not offer STARTTLS got the message in the clear. */
    #[Test]
    public function mail_to_any_other_server_requires_tls(): void
    {
        foreach (['smtp.example.com' => true, '8.8.8.8' => true, '::ffff:8.8.8.8' => true, '134744072' => true, '0x08080808' => true, 'no-such-host-here' => true, '2130706433' => false, '::ffff:10.0.0.1' => false, '127.0.0.1' => false, '10.1.2.3' => false, '[::1]' => false, 'localhost' => false] as $host => $required) {
            config(['mail.mailers.m-'.$host => null]);
            $config = config('mail.mailers');
            $config['m'] = ['transport' => 'smtp', 'host' => (string) $host, 'port' => 25, 'auto_tls' => false];
            config(['mail.mailers' => $config]);
            Mail::purge('m');
            $transport = Mail::mailer('m')->getSymfonyTransport();
            $this->assertInstanceOf(QuantumSafeMailTransport::class, $transport);
            $this->assertSame($required, $transport->smtp->isTlsRequired(), (string) $host);
            $this->assertSame($required, $transport->smtp->isAutoTls(), (string) $host);
            $this->assertSame(! $required, QuantumSafeMailManager::isLocal((string) $host));
        }
        $this->assertFalse(QuantumSafeMailManager::isLocal(null));
        // a name is what it resolves to, with a dot or without: a search domain can make "mail" a server elsewhere
        foreach ([[['172.18.0.5'], true], [['10.0.0.5', 'fd00::5'], true], [['127.0.0.1', '::1'], true], [['8.8.8.8'], false], [['10.0.0.5', '2001:4860:4860::8888'], false], [['169.254.169.254'], false], [['0.0.0.0'], false], [[], false]] as [$addresses, $local]) {
            foreach (['mail', 'mail.example.com'] as $name) {
                $this->assertSame($local, QuantumSafeMailManager::isLocal($name, fn (): array => $addresses), json_encode($addresses));
            }
        }
        $this->assertTrue(QuantumSafeTls::isRefusal(new \RuntimeException('TLS required but neither TLS or STARTTLS are in use.')));
    }

    /** What libraries with their own HTTP report is explained when it is logged; an ordinary failure is not. */
    #[Test]
    public function a_logged_exception_of_another_client_is_explained(): void
    {
        Log::spy();
        $this->app->make('events')->dispatch(new \Illuminate\Log\Events\MessageLogged('error', 'x', ['exception' => new \RuntimeException('call failed', 0, new \RuntimeException('cURL error 35: TLS connect error: error:0A000460:SSL routines::tlsv1 alert no application protocol'))]));
        Log::shouldHaveReceived('error')->once();
        $this->app->make('events')->dispatch(new \Illuminate\Log\Events\MessageLogged('error', 'x', ['exception' => new \RuntimeException('cURL error 28: Operation timed out')]));
        $this->app->make('events')->dispatch(new \Illuminate\Log\Events\MessageLogged('error', 'x', ['error' => 'alert handshake failure']));
        // an Http call's was explained when it failed
        $this->app->make('events')->dispatch(new \Illuminate\Log\Events\MessageLogged('error', 'x', ['exception' => new \Illuminate\Http\Client\ConnectionException('cURL error 35: alert handshake failure')]));
        Log::shouldHaveReceived('error')->once();
    }

    /** PHP's TLS streams pick their versions past OPENSSL_CONF: one opened anywhere else would accept TLS 1.2. */
    #[Test]
    public function no_other_code_opens_a_tls_stream(): void
    {
        $this->assertNull(config('logging.channels.papertrail'), 'its handler opens a TLS stream whose versions cannot be set');
        $root = dirname(base_path());
        $found = [];
        $dirs = [...(glob($root.'/webos/packages/*/src') ?: []), $root.'/webos/app', ...(glob($root.'/modules/*/backend/src') ?: [])];
        $this->assertGreaterThan(30, count($dirs));
        foreach ($dirs as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && preg_match('~[\'"](?:ssl|tls(?:v1\.\d)?)://|\b(?:p?fsockopen|stream_socket_client|stream_socket_enable_crypto|new \\\\?SoapClient)\b|\b(?:file_get_contents|fopen|copy|get_headers|getimagesize|simplexml_load_file)\(\s*[\'"]https:~i', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $found);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function weakConfigurations(): array
    {
        return [
            'mysql' => [['database.connections.mysql.options' => [\Pdo\Mysql::ATTR_SSL_CA => '/ca.pem']], 'MYSQL_ATTR_SSL_CA'],
            'another mysql' => [['database.connections.x' => ['driver' => 'mariadb', 'options' => [\Pdo\Mysql::ATTR_SSL_CERT => '/c.pem']]], 'MYSQL_ATTR_SSL_CA'],
            'redis by its url' => [['database.redis.default.url' => 'tls://valkey:6379'], 'REDIS_SCHEME=tls'],
            'redis by its host' => [['database.redis.cache.host' => 'tls://valkey'], 'REDIS_SCHEME=tls'],
            'redis, not pinned' => [['database.redis.x' => ['host' => 'valkey', 'scheme' => 'tls']], 'REDIS_SCHEME=tls'],
        ];
    }

    /**
     * PHP's MySQL driver cannot be told a TLS version, and a Redis address is not told one: nothing starts, instead of a
     * weaker connection.
     *
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[DataProvider('weakConfigurations')]
    public function a_connection_whose_tls_cannot_be_pinned_stops_the_start(array $config, string $setting): void
    {
        QuantumSafeTls::boot($this->app);
        config($config);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($setting);
        QuantumSafeTls::boot($this->app);
    }

    /** The settings that turn TLS on in a configuration file pin its version there, or are refused when the platform starts. */
    #[Test]
    public function every_configuration_file_pins_the_tls_of_its_streams(): void
    {
        $root = dirname(base_path());
        $files = [...(glob($root.'/webos/config/*.php') ?: []), ...(glob($root.'/modules/*/service/config/*.php') ?: [])];
        $this->assertGreaterThan(60, count($files));
        $pinned = 0;
        foreach ($files as $file) {
            // the papertrail channel is taken away when the platform starts: no_other_code_opens_a_tls_stream
            $text = str_replace("'connectionString' => 'tls://'", '', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('~[\'"](?:ssl|tls(?:v1\.\d)?|rediss)://~i', $text, $file);
            // Reverb's client ignores the context: it is pinned where it is made, see the connection "reverb"
            if (basename($file) !== 'reverb.php') {
                $blocks = preg_split('/[\'"]scheme[\'"]\s*=>\s*[\'"]tls[\'"]/', $text) ?: [];
                foreach (array_slice($blocks, 1) as $block) {
                    $this->assertMatchesRegularExpression('/^[^;]{0,200}[\'"]crypto_method[\'"] => (?:\\\\?NewSolari\\\\Core\\\\Http\\\\)?QuantumSafeTls::METHOD/', $block, $file);
                    $pinned++;
                }
            }
        }
        $this->assertGreaterThan(1, $pinned);
    }

    private function serve(string $server, string $mode): int
    {
        [$version, $groups, $ciphers] = self::SERVERS[$server];
        $conf = $this->dir.'/server.cnf';
        file_put_contents($conf, "openssl_conf = i\n[i]\nssl_conf = s\n[s]\nsystem_default = t\n[t]\nGroups = {$groups}\nCipherString = {$ciphers}\n");
        $this->servers[] = $process = proc_open([PHP_BINARY, __DIR__.'/Support/tls_server.php', $mode, $version, $this->dir.'/server.pem'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['OPENSSL_CONF' => $conf] + getenv());
        $this->assertIsResource($process);

        return (int) fgets($pipes[1]);
    }

    /**
     * @param  list<string>  $kinds
     * @return array{out: array<string, string>, log: list<array{string, string|null}>}
     */
    private function connect(int $port, array $kinds): array
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/Support/tls_client.php', base_path(), (string) $port, ...$kinds], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['OPENSSL_CONF' => dirname(base_path()).'/docker/php/openssl-outbound.cnf', 'REDIS_SCHEME' => 'tls', 'REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => (string) $port, 'REDIS_URL' => '', 'REDIS_PASSWORD' => '', 'REDIS_MAX_RETRIES' => '0', 'REDIS_TLS_VERIFY_PEER' => 'false', 'REDIS_TLS_VERIFY_PEER_NAME' => 'false'] + getenv());
        $this->assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $this->assertStringContainsString('@@', $out, $out.$err);

        return json_decode(substr($out, strrpos($out, '@@') + 2), true, flags: JSON_THROW_ON_ERROR);
    }
}
