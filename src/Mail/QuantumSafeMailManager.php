<?php

declare(strict_types=1);

namespace NewSolari\Core\Mail;

use Illuminate\Mail\MailManager;
use NewSolari\Core\Http\QuantumSafeTls;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Mail to an SMTP server goes over quantum-resistant TLS (QuantumSafeTls) or not at all. The framework's transport
 * takes TLS 1.1 and 1.2 too, and sends in the clear to a server that does not offer STARTTLS. A server whose addresses
 * are all this machine's or its private network's (Mailpit) may still be spoken to in the clear; when it does offer TLS, the same rule holds.
 */
class QuantumSafeMailManager extends MailManager
{
    /** @param  array<string, mixed>  $config */
    public function createSymfonyTransport(array $config): TransportInterface
    {
        $transport = parent::createSymfonyTransport($config);

        return $transport instanceof EsmtpTransport ? new QuantumSafeMailTransport($transport) : $transport;
    }

    /** @param  array<string, mixed>  $config */
    protected function configureSmtpTransport(EsmtpTransport $transport, array $config): EsmtpTransport
    {
        $transport = parent::configureSmtpTransport($transport, $config);
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setStreamOptions(array_replace_recursive($stream->getStreamOptions(), ['ssl' => ['crypto_method' => QuantumSafeTls::METHOD]]));
        }
        if (! self::isLocal($config['host'] ?? null)) {
            $transport->setAutoTls(true);
            $transport->setRequireTls(true);
        }

        return $transport;
    }

    /**
     * Does the host resolve to loopback and private addresses only? The resolver also reads the other spellings of an
     * address (134744072, 0x08080808), as the connection will.
     *
     * @param  (\Closure(string): list<string>)|null  $resolver  tests give one
     */
    public static function isLocal(mixed $host, ?\Closure $resolver = null): bool
    {
        if (! is_string($host) || $host === '') {
            return false;
        }
        $addresses = ($resolver ?? self::addressesOf(...))(trim($host, '[]'));

        return $addresses !== [] && array_all($addresses, static function (string $address): bool {
            $address = (string) preg_replace('/^::ffff:(?=\d+\.)/i', '', $address);

            return $address === '::1' || str_starts_with($address, '127.')
                || (filter_var($address, FILTER_VALIDATE_IP) !== false && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false);
        });
    }

    /** @return list<string> every address, IPv4 and IPv6, that a connection to the host may use */
    private static function addressesOf(string $host): array
    {
        $addresses = [];
        foreach (@socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) ?: [] as $found) {
            $address = (array) (socket_addrinfo_explain($found)['ai_addr'] ?? []);
            $address = $address['sin_addr'] ?? $address['sin6_addr'] ?? null;
            $addresses[] = is_string($address) ? $address : 'unknown';
        }

        return $addresses;
    }
}
