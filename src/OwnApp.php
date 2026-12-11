<?php

declare(strict_types=1);

namespace ComplyRobin\Runner;

use Closure;

/**
 * The app the runner itself runs in, when that is a Laravel Cloud environment the runner also redeploys. After such
 * a redeploy the runner can look at its own settings and see whether the app really runs on the new key, before the
 * old keys are retired. Only the last few characters are ever compared.
 */
final readonly class OwnApp
{
    /** @var Closure(string): ?string */
    private Closure $read;

    /**
     * @param  string  $environmentId  the Laravel Cloud environment this process runs in
     * @param  (Closure(string): ?string)|null  $read  reads one of the app's settings by name
     */
    public function __construct(public string $environmentId, ?Closure $read = null)
    {
        $this->read = $read ?? static function (string $name): ?string {
            $value = getenv($name);
            $value = is_string($value) ? $value : ($_SERVER[$name] ?? $_ENV[$name] ?? null);

            return is_string($value) ? $value : null;
        };
    }

    public function runsOn(string $setting, string $endsWith): bool
    {
        $value = ($this->read)($setting);

        return is_string($value) && $endsWith !== '' && str_ends_with(trim($value), $endsWith);
    }
}
