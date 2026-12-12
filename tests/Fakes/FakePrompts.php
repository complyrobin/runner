<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Tests\Fakes;

use ComplyRobin\Runner\Setup\Prompts;
use RuntimeException;

/**
 * Answers the guided setup's questions from queues and keeps everything it was told.
 */
final class FakePrompts implements Prompts
{
    /** @var list<string> */
    public array $said = [];

    /** @var list<string> */
    public array $asked = [];

    /**
     * @param  list<string>  $secrets
     * @param  list<bool>  $confirms
     * @param  list<int>  $choices
     */
    public function __construct(private array $secrets = [], private array $confirms = [], private array $choices = []) {}

    public function say(string $line): void
    {
        $this->said[] = $line;
    }

    public function secret(string $question): string
    {
        $this->asked[] = $question;

        return array_shift($this->secrets) ?? throw new RuntimeException("No answer for: {$question}");
    }

    public function confirm(string $question, bool $default = true): bool
    {
        $this->asked[] = $question;

        return array_shift($this->confirms) ?? throw new RuntimeException("No answer for: {$question}");
    }

    public function choose(string $question, array $options): int
    {
        $this->asked[] = $question.' ['.implode(', ', $options).']';

        return array_shift($this->choices) ?? throw new RuntimeException("No answer for: {$question}");
    }

    public function output(): string
    {
        return implode("\n", $this->said);
    }
}
