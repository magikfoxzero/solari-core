<?php

namespace NewSolari\Core\Tests\Support;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/**
 * Records every log line the application writes (through the real logger: the MessageLogged
 * event), so a test can check that a security decision was logged with the facts an operator
 * needs: who, which partition, which path, from which address.
 *
 * Not autoloaded (the core package's tests are not in webos's autoload-dev): require_once it.
 */
trait CapturesLogs
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $capturedLogs = [];

    protected function captureLogs(): void
    {
        $this->capturedLogs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->capturedLogs[] = ['level' => $event->level, 'message' => (string) $event->message, 'context' => $event->context];
        });
    }

    /**
     * The contexts of the lines logged at $level with exactly $message.
     *
     * @return list<array<mixed>>
     */
    protected function loggedContexts(string $level, string $message): array
    {
        $contexts = [];
        foreach ($this->capturedLogs as $line) {
            if ($line['level'] === $level && $line['message'] === $message) {
                $contexts[] = $line['context'];
            }
        }

        return $contexts;
    }

    /**
     * Exactly one line was logged at $level with $message, and its context carries $expected
     * (every key with an identical value; other keys - shared context - may be present too).
     *
     * @param  array<string, mixed>  $expected
     */
    protected function assertLoggedOnce(string $level, string $message, array $expected = []): void
    {
        $contexts = $this->loggedContexts($level, $message);
        $this->assertCount(1, $contexts, "one {$level} '{$message}' expected; logged: ".json_encode($this->capturedLogs));
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $contexts[0], "'{$message}' context lacks '{$key}': ".json_encode($contexts[0]));
            $this->assertSame($value, $contexts[0][$key], "'{$message}' context '{$key}'");
        }
    }

    /**
     * The messages logged at $level, in order.
     *
     * @return list<string>
     */
    protected function loggedMessages(string $level): array
    {
        $messages = [];
        foreach ($this->capturedLogs as $line) {
            if ($line['level'] === $level) {
                $messages[] = $line['message'];
            }
        }

        return $messages;
    }

    protected function assertNotLogged(string $message): void
    {
        foreach ($this->capturedLogs as $line) {
            $this->assertNotSame($message, $line['message'], "'{$message}' was logged: ".json_encode($line));
        }
    }

    protected function forgetCapturedLogs(): void
    {
        $this->capturedLogs = [];
    }
}
