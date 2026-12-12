<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Setup;

/**
 * How the guided setup talks to the person at the keyboard. A hidden answer is never shown or kept.
 */
interface Prompts
{
    public function say(string $line): void;

    /**
     * An answer typed without showing on screen, for a token.
     */
    public function secret(string $question): string;

    public function confirm(string $question, bool $default = true): bool;

    /**
     * @param  list<string>  $options
     * @return int the position of the chosen option
     */
    public function choose(string $question, array $options): int;
}
