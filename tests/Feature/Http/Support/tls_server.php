<?php

// A throwaway server for QuantumSafeTlsTest: php tls_server.php <https|redis|smtps|smtp|smtp-plain> <tls version> <certificate>.
// Its key exchange groups come from OPENSSL_CONF. Prints its port, then serves until it is killed.
[, $mode, $version, $pem] = $argv;
$method = $version === '1.2' ? STREAM_CRYPTO_METHOD_TLSv1_2_SERVER : STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'crypto_method' => $method]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $text, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo (int) substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
while (true) {
    $client = @stream_socket_accept($server, 30);
    if (! $client) {
        exit;
    }
    stream_set_timeout($client, 5);
    if (in_array($mode, ['https', 'redis', 'smtps'], true) && ! @stream_socket_enable_crypto($client, true, $method)) {
        fclose($client);

        continue;
    }
    if ($mode === 'https') {
        while (($line = fgets($client)) !== false && trim($line) !== '') {
        }
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        fclose($client);

        continue;
    }
    if ($mode === 'redis') {
        while (($line = fgets($client)) !== false) {
            if ($line[0] === '*') {
                $command = [];
                for ($i = (int) substr($line, 1); $i > 0; $i--) {
                    fgets($client);
                    $command[] = trim((string) fgets($client));
                }
                fwrite($client, strtoupper($command[0] ?? '') === 'PING' ? "+PONG\r\n" : "+OK\r\n");
            }
        }
        fclose($client);

        continue;
    }
    fwrite($client, "220 test\r\n");
    $body = false;
    while (($line = fgets($client)) !== false) {
        if ($body) {
            if (rtrim($line) === '.') {
                $body = false;
                fwrite($client, "250 taken\r\n");
            }

            continue;
        }
        $verb = strtoupper(substr($line, 0, 4));
        if ($verb === 'EHLO') {
            $offer = $mode === 'smtp' && ! isset(stream_get_meta_data($client)['crypto']);
            fwrite($client, $offer ? "250-test\r\n250 STARTTLS\r\n" : "250 test\r\n");
        } elseif ($verb === 'STAR') {
            fwrite($client, "220 go\r\n");
            if (! @stream_socket_enable_crypto($client, true, $method)) {
                break;
            }
        } elseif ($verb === 'DATA') {
            $body = true;
            fwrite($client, "354 go\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        } else {
            fwrite($client, "250 ok\r\n");
        }
    }
    fclose($client);
}
