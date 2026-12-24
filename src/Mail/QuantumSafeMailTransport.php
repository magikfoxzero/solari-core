<?php

declare(strict_types=1);

namespace NewSolari\Core\Mail;

use NewSolari\Core\Http\QuantumSafeTls;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** The SMTP transport, saying in the log when the server's encryption was too weak (QuantumSafeMailManager). */
final class QuantumSafeMailTransport implements TransportInterface
{
    public function __construct(public readonly EsmtpTransport $smtp) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->smtp->send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            if (QuantumSafeTls::isRefusal($e)) {
                $stream = $this->smtp->getStream();
                QuantumSafeTls::logRefusal($stream instanceof SocketStream ? $stream->getHost() : 'mail server');
            }

            throw $e;
        }
    }

    public function __toString(): string
    {
        return (string) $this->smtp;
    }
}
