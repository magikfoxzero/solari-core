<?php

// Every kind of outgoing connection the platform makes, for QuantumSafeTlsTest: php tls_client.php <app dir> <port> <kind>...
// A process of its own, because OpenSSL reads OPENSSL_CONF when PHP starts. Prints {kind: "ok" or the error} and the log.
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;

[, $appDir, $port] = $argv;
require $appDir.'/vendor/autoload.php';
$app = require $appDir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$log = [];
Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$log): void {
    $log[] = [$m->message, $m->context['remote_service'] ?? null];
});
config(['logging.default' => 'null', 'mail.from' => ['address' => 'a@example.com', 'name' => 'a']]);
$mail = function (string $scheme) use ($port): void {
    config(['mail.mailers.probe-'.$scheme => ['transport' => 'smtp', 'scheme' => $scheme, 'host' => '127.0.0.1', 'port' => (int) $port, 'verify_peer' => false, 'timeout' => 5]]);
    Mail::mailer('probe-'.$scheme)->raw('hello', fn ($m) => $m->to('b@example.com')->subject('s'));
};
$redis = function (string $connection): void {
    Redis::connection($connection)->ping();
    Redis::purge($connection); // the test server serves one connection at a time
};
$url = "https://127.0.0.1:{$port}/";
$kinds = [
    'curl' => function () use ($url): void {
        $c = curl_init($url);
        // asks for "1.2 or newer", as many libraries do
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2, CURLOPT_TIMEOUT => 5]);
        if (curl_exec($c) === false) {
            throw new RuntimeException(curl_error($c));
        }
    },
    'guzzle' => fn () => (new GuzzleHttp\Client())->get($url, ['verify' => false, 'timeout' => 5]),
    'http' => fn () => Http::withoutVerifying()->timeout(5)->get($url),
    'http-stream' => fn () => Http::withoutVerifying()->withOptions(['stream' => true])->timeout(5)->get($url)->body(),
    'smtp' => fn () => $mail('smtp'),
    'smtps' => fn () => $mail('smtps'),
    'redis' => fn () => $redis('default'),
    'reverb' => function () use ($port): void {
        // pinned without the help of the configuration, as with a tls:// REDIS_URL
        config(['reverb.servers.reverb.scaling.server.context.stream' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $done = null;
        $app = app(Laravel\Reverb\Servers\Reverb\Publishing\RedisClientFactory::class)->make(React\EventLoop\Loop::get(), "rediss://127.0.0.1:{$port}/?timeout=5");
        $app->then(function ($client) use (&$done): void {
            $done = true;
            $client->close();
        }, function (Throwable $e) use (&$done): void {
            $done = $e;
        });
        while ($done === null) {
            React\EventLoop\Loop::addTimer(0.05, fn () => React\EventLoop\Loop::stop());
            React\EventLoop\Loop::run();
        }
        if ($done instanceof Throwable) {
            throw $done;
        }
    },
    'redis-cache' => fn () => $redis('cache'),
];
$out = [];
foreach (array_slice($argv, 3) as $kind) {
    try {
        $kinds[$kind]();
        $out[$kind] = 'ok';
    } catch (Throwable $e) {
        $out[$kind] = (NewSolari\Core\Http\QuantumSafeTls::isRefusal($e) ? 'refused: ' : 'other: ').$e->getMessage();
    }
}
echo "\n@@", json_encode(['out' => $out, 'log' => $log], JSON_INVALID_UTF8_SUBSTITUTE), "\n";
