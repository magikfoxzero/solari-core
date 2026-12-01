<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Console\Command;
use InvalidArgumentException;
use NewSolari\Core\Support\ConsoleOption;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

/**
 * A refused option says which option and what was given: the text in quotes (so a stray space,
 * ' 5', is visible in the scheduler's failure log), or the type of an array option.
 */
class ConsoleOptionRefusalMessageTest extends TestCase
{
    /** @param array<string, mixed> $options */
    private function command(array $options): Command
    {
        $command = new class extends Command
        {
            protected $signature = 'probe:whole-number-message {--days=} {--ids=*}';

            public function handle(): int
            {
                return self::SUCCESS;
            }
        };
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput($options, $command->getDefinition()));

        return $command;
    }

    private function refusal(array $options, string $name): string
    {
        try {
            ConsoleOption::wholeNumber($this->command($options), $name, 30);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('accepted '.json_encode($options));
    }

    #[Test]
    public function test_the_text_given_is_quoted(): void
    {
        $this->assertSame('The --days option must be a whole number (0 or more), "abc" given.', $this->refusal(['--days' => 'abc'], 'days'));
        $this->assertSame('The --days option must be a whole number (0 or more), " 5" given.', $this->refusal(['--days' => ' 5'], 'days'));
    }

    #[Test]
    public function test_an_array_option_is_named_by_its_type(): void
    {
        $this->assertSame('The --ids option must be a whole number (0 or more), array given.', $this->refusal(['--ids' => ['1']], 'ids'));
    }
}
