<?php

declare(strict_types=1);

namespace ComplyRobin\Runner;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * A rotation that is half-way: the new key is made, tested and saved everywhere, and the redeploys have started.
 * What is left is to see the redeploys finish and retire the old keys.
 *
 * Holds ids, times and the key's short hint only, never a key, so it can be sent to ComplyRobin as a progress report
 * and handed back in a finish job. That lets a later check-in finish a rotation whose own process was replaced by
 * the redeploy (a runner inside the app it redeploys), or whose workflow was cancelled while it waited.
 */
final readonly class Started
{
    /**
     * @param  list<array{type: string, target: string, id: string}>  $deployments  each redeploy: the destination type, what was redeployed, and the deployment's id
     * @param  array<string, string>  $identity  see NewKey::$identity
     * @param  list<array{type: string, target: string, setting: string, ends_with: string}>  $confirm  settings that end with these characters once an app runs on the new key
     * @param  DateTimeImmutable|null  $deployingSince  when ComplyRobin recorded the progress report; null while the rotation is still in the process that started it
     */
    public function __construct(
        public string $keyId,
        public string $hint,
        public ?int $expiresAt,
        public DateTimeImmutable $rotatedAt,
        public array $deployments = [],
        public array $identity = [],
        public array $confirm = [],
        public ?DateTimeImmutable $deployingSince = null,
    ) {}

    public function resumed(): bool
    {
        return $this->deployingSince instanceof DateTimeImmutable;
    }

    /**
     * The key as the provider knows it, without its value: enough to retire every other key.
     */
    public function key(): NewKey
    {
        return new NewKey($this->keyId, '', $this->expiresAt, $this->hint, identity: $this->identity);
    }

    /**
     * @return list<string>
     */
    public function deploymentIds(): array
    {
        return array_values(array_filter(array_column($this->deployments, 'id'), static fn (string $id): bool => $id !== ''));
    }

    /**
     * The progress report's fields.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'rotated_at' => self::iso($this->rotatedAt),
            'new_key' => [
                'id' => $this->keyId,
                'hint' => $this->hint,
                'expires_at' => $this->expiresAt === null ? null : self::iso(new DateTimeImmutable('@'.$this->expiresAt)),
            ],
            'deploying' => $this->deployments,
            'confirm' => $this->confirm === [] ? null : $this->confirm,
            'identity' => $this->identity === [] ? null : $this->identity,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * From a finish job's "started", which is the progress report as ComplyRobin kept it.
     *
     * @param  array<string, mixed>  $started
     */
    public static function fromArray(array $started): self
    {
        $keyId = $started['new_key']['id'] ?? null;

        try {
            $rotatedAt = new DateTimeImmutable((string) ($started['rotated_at'] ?? 'invalid'));
            $since = new DateTimeImmutable((string) ($started['since'] ?? $started['rotated_at']));
            $expiresAt = isset($started['new_key']['expires_at']) ? (new DateTimeImmutable((string) $started['new_key']['expires_at']))->getTimestamp() : null;
        } catch (Throwable) {
            $rotatedAt = null;
        }

        if (! is_string($keyId) || $keyId === '' || ! $rotatedAt instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('ComplyRobin sent a finish job without the rotation it finishes. Update complyrobin/runner.');
        }

        return new self(
            keyId: $keyId,
            hint: (string) ($started['new_key']['hint'] ?? ''),
            expiresAt: $expiresAt ?? null,
            rotatedAt: $rotatedAt,
            deployments: self::rows($started['deploying'] ?? null, ['type', 'target', 'id']),
            identity: array_filter(is_array($started['identity'] ?? null) ? $started['identity'] : [], is_string(...)),
            confirm: self::rows($started['confirm'] ?? null, ['type', 'target', 'setting', 'ends_with']),
            deployingSince: $since ?? $rotatedAt,
        );
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, string>>
     */
    private static function rows(mixed $rows, array $keys): array
    {
        $kept = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $picked = [];

            foreach ($keys as $key) {
                if (! is_array($row) || ! is_string($row[$key] ?? null)) {
                    continue 2;
                }

                $picked[$key] = $row[$key];
            }

            $kept[] = $picked;
        }

        return $kept;
    }

    private static function iso(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
