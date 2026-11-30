<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Console\Command;
use NewSolari\Core\Support\ConsoleOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

class ConsoleOptionTest extends TestCase
{
    /** @param array<string, mixed> $options */
    private function command(array $options): Command
    {
        $command = new class extends Command
        {
            protected $signature = 'probe:whole-number {--days=} {--ids=*}';

            public function handle(): int
            {
                return self::SUCCESS;
            }
        };
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput($options, $command->getDefinition()));

        return $command;
    }

    #[Test]
    public function an_absent_or_empty_option_is_the_default(): void
    {
        $this->assertSame(30, ConsoleOption::wholeNumber($this->command([]), 'days', 30));
        $this->assertSame(30, ConsoleOption::wholeNumber($this->command(['--days' => '']), 'days', 30));
    }

    #[Test]
    public function digits_are_their_value(): void
    {
        $this->assertSame(0, ConsoleOption::wholeNumber($this->command(['--days' => '0']), 'days', 30));
        $this->assertSame(7, ConsoleOption::wholeNumber($this->command(['--days' => '007']), 'days', 30));
        $this->assertSame(90, ConsoleOption::wholeNumber($this->command(['--days' => '90']), 'days', 30));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function notWholeNumbers(): iterable
    {
        yield 'a word' => ['days', 'abc'];
        yield 'negative' => ['days', '-1'];
        yield 'a fraction' => ['days', '1.5'];
        yield 'exponent' => ['days', '1e3'];
        yield 'too large' => ['days', '99999999999999999999'];
        yield 'an array option' => ['ids', ['1']];
    }

    /** `(int)` made these 0 (or 1): a retention of 0 days deletes everything. */
    #[Test]
    #[DataProvider('notWholeNumbers')]
    public function anything_else_is_refused(string $name, mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--'.$name);
        ConsoleOption::wholeNumber($this->command(['--'.$name => $value]), $name, 30);
    }
}
