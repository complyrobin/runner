<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Laravel;

use ComplyRobin\Runner\Setup\Prompts;
use Illuminate\Console\Command;

/**
 * The guided setup's questions, asked through an Artisan command.
 */
final readonly class CommandPrompts implements Prompts
{
    public function __construct(private Command $command) {}

    public function say(string $line): void
    {
        $this->command->line($line);
    }

    public function secret(string $question): string
    {
        $answer = $this->command->secret($question);

        return is_string($answer) ? $answer : '';
    }

    public function confirm(string $question, bool $default = true): bool
    {
        return $this->command->confirm($question, $default);
    }

    public function choose(string $question, array $options): int
    {
        $chosen = $this->command->choice($question, $options, 0);
        $position = array_search($chosen, $options, true);

        return is_int($position) ? $position : 0;
    }
}
