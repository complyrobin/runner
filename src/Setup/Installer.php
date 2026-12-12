<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Setup;

use Closure;
use ComplyRobin\Runner\Checker;
use ComplyRobin\Runner\Config;
use ComplyRobin\Runner\Exceptions\ApiError;
use ComplyRobin\Runner\Factory;
use ComplyRobin\Runner\Http\HttpClient;
use ComplyRobin\Runner\Http\Request;
use ComplyRobin\Runner\LaravelCloud\LaravelCloudClient;
use ComplyRobin\Runner\OpenAi\OpenAiClient;
use ComplyRobin\Runner\Support\Redact;
use Throwable;

/**
 * The guided setup behind `php artisan complyrobin:install`, run on the developer's own computer. It links the app
 * to ComplyRobin with a code the person allows in their browser, asks for the admin tokens and tests them, saves
 * everything into the app's own Laravel Cloud environment (or its .env), and sends ComplyRobin the first test.
 *
 * The admin tokens go from the keyboard to the provider they belong to and to the app's own settings. They are never
 * sent to ComplyRobin, printed or written anywhere else.
 */
final class Installer
{
    public const int OK = 0;

    public const int FAILED = 1;

    private const int ATTEMPTS = 3;

    /** @var Closure(int): void */
    private Closure $sleep;

    /** @var list<string> every token typed or received, kept out of every message */
    private array $secrets = [];

    /**
     * @param  (Closure(string): void)|null  $openBrowser  opens the approval page; the address is always printed too
     * @param  (Closure(array<string, string>): bool)|null  $writeEnv  saves settings to the app's .env; null when there is none
     * @param  (Closure(int): void)|null  $sleep
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Prompts $prompts,
        private readonly string $appName,
        private readonly string $apiUrl = Config::DEFAULT_API_URL,
        private readonly ?Closure $openBrowser = null,
        private readonly ?Closure $writeEnv = null,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function run(): int
    {
        try {
            $token = $this->link();

            if ($token === null) {
                return self::FAILED;
            }

            $settings = ['COMPLYROBIN_TOKEN' => $token];

            if ($this->apiUrl !== Config::DEFAULT_API_URL) {
                $settings['COMPLYROBIN_API_URL'] = $this->apiUrl;
            }

            $settings += $this->openAi();
            [$cloud, $environment, $cloudSettings] = $this->laravelCloud();
            $settings += $cloudSettings;

            $saved = $cloud !== null && $environment !== null
                ? $this->saveToLaravelCloud($cloud, $environment, $settings)
                : $this->saveLocally($settings);

            $this->firstCheck($settings);
            $this->prompts->say('');

            if (! $saved) {
                return self::FAILED;
            }

            $this->prompts->say($cloud !== null
                ? 'Done. Commit composer.json and composer.lock and deploy. Rotation starts by itself, from your app\'s scheduler: make sure the scheduler is switched on for this environment in Laravel Cloud.'
                : 'Done. Commit composer.json and composer.lock and deploy. Rotation starts by itself, from your app\'s scheduler (php artisan schedule:run every minute).');
            $this->prompts->say('Next, in ComplyRobin: open a credential and choose Set up automatic rotation.');

            return self::OK;
        } catch (Throwable $exception) {
            $this->prompts->say('The setup stopped: '.$this->safe($exception->getMessage()));

            return self::FAILED;
        }
    }

    /**
     * Shows a code, waits for a member to allow it in ComplyRobin, and collects the runner token.
     */
    private function link(): ?string
    {
        $started = $this->http->send(new Request('POST', $this->address('links'), [], ['name' => $this->appName]));

        if (! $started->successful()) {
            $this->prompts->say('ComplyRobin could not start the link: '.$this->safe(ApiError::from('ComplyRobin', $started)->getMessage()));

            return null;
        }

        $link = $started->json();
        $code = $link['user_code'] ?? null;
        $secret = $link['device_secret'] ?? null;
        $url = $link['verification_url'] ?? null;

        if (! is_string($code) || ! is_string($secret) || ! is_string($url)) {
            $this->prompts->say('ComplyRobin could not start the link. Try again in a minute.');

            return null;
        }

        $this->secrets[] = $secret;
        $interval = max(1, min(30, is_int($link['interval'] ?? null) ? $link['interval'] : 3));
        $expiresIn = max($interval, min(3600, is_int($link['expires_in'] ?? null) ? $link['expires_in'] : 600));

        $this->prompts->say('Step 1 of 4: link this app to ComplyRobin');
        $this->prompts->say("Open {$url}");
        $this->prompts->say("Check the page shows this code, then press Allow: {$code}");
        $this->prompts->say('Waiting for you to press Allow…');

        if ($this->openBrowser instanceof Closure) {
            ($this->openBrowser)($url);
        }

        for ($waited = 0; $waited < $expiresIn; $waited += $interval) {
            ($this->sleep)($interval);

            $answer = $this->http->send(new Request('POST', $this->address('links/token'), [], ['device_secret' => $secret]));

            if ($answer->status === 202 || $answer->status === 429) {
                continue;
            }

            $token = $answer->json()['token'] ?? null;

            if ($answer->status === 200 && is_string($token) && preg_match(Config::TOKEN_PATTERN, $token) === 1) {
                $this->secrets[] = $token;
                $organisation = $answer->json()['organisation'] ?? null;
                $this->prompts->say('Linked'.(is_string($organisation) && $organisation !== '' ? " to {$organisation}" : '').'.');

                return $token;
            }

            break;
        }

        $this->prompts->say('The code expired or was already used. Run the command again to get a new one.');

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function openAi(): array
    {
        $this->prompts->say('');
        $this->prompts->say('Step 2 of 4: where your keys are made');

        if (! $this->prompts->confirm('Does this app use OpenAI keys?')) {
            $this->prompts->say('Skipped. For AWS or Google Cloud keys, add the runner\'s settings by hand: see the README.');

            return [];
        }

        $this->prompts->say('Make an admin key at https://platform.openai.com/settings/organization/admin-keys');

        $key = $this->testedToken('OpenAI admin key', function (string $key): void {
            (new OpenAiClient($this->http, $key))->check();
        });

        return $key === null ? [] : ['COMPLYROBIN_OPENAI_ADMIN_KEY' => $key];
    }

    /**
     * @return array{0: LaravelCloudClient|null, 1: string|null, 2: array<string, string>}
     */
    private function laravelCloud(): array
    {
        $this->prompts->say('');
        $this->prompts->say('Step 3 of 4: where your keys go');

        if (! $this->prompts->confirm('Does this app run on Laravel Cloud?')) {
            return [null, null, []];
        }

        $this->prompts->say('Make an API token in Laravel Cloud: your organisation\'s settings, then API tokens.');

        $token = $this->testedToken('Laravel Cloud API token', function (string $token): void {
            (new LaravelCloudClient($this->http, $token))->check();
        });

        if ($token === null) {
            return [null, null, []];
        }

        $cloud = new LaravelCloudClient($this->http, $token);
        $application = $this->pick('Which application is this project?', $cloud->applications());

        if ($application === null) {
            $this->prompts->say('This token can\'t see any application, so the settings can\'t be saved to Laravel Cloud.');

            return [null, null, ['COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN' => $token]];
        }

        $environment = $this->pick('Which environment?', $cloud->environments($application));

        if ($environment === null) {
            $this->prompts->say('That application has no environment yet, so the settings can\'t be saved to Laravel Cloud.');

            return [null, null, ['COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN' => $token]];
        }

        return [$cloud, $environment, ['COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN' => $token, 'COMPLYROBIN_LARAVEL_CLOUD_ENVIRONMENT' => $environment]];
    }

    /**
     * Saves each setting as a sealed secret on the environment: updated where it is already there, made and attached
     * where it isn't.
     *
     * @param  array<string, string>  $settings
     */
    private function saveToLaravelCloud(LaravelCloudClient $cloud, string $environment, array $settings): bool
    {
        $this->prompts->say('');
        $this->prompts->say('Step 4 of 4: save the settings');

        try {
            $existing = array_column($cloud->environmentSecrets($environment), 'id', 'name');
            $made = [];

            foreach ($settings as $name => $value) {
                if (isset($existing[$name])) {
                    $cloud->updateSecret($existing[$name], $name, $value);
                } else {
                    $made[] = $cloud->createSecret($name, $value);
                }
            }

            if ($made !== []) {
                $cloud->attachSecrets($environment, $made);
            }
        } catch (Throwable $exception) {
            $this->prompts->say('Laravel Cloud didn\'t save the settings: '.$this->safe($exception->getMessage()));

            return $this->saveLocally($settings, false);
        }

        $this->prompts->say('Saved to your Laravel Cloud environment, sealed so only Laravel Cloud can open them: '.implode(', ', array_keys($settings)).'.');

        return true;
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function saveLocally(array $settings, bool $heading = true): bool
    {
        if ($heading) {
            $this->prompts->say('');
            $this->prompts->say('Step 4 of 4: save the settings');
        }

        if ($this->writeEnv instanceof Closure && $this->prompts->confirm('Save the settings to this project\'s .env file?') && ($this->writeEnv)($settings)) {
            $this->prompts->say('Saved to .env: '.implode(', ', array_keys($settings)).'. Set the same values on your server, and keep .env out of your repository.');

            return true;
        }

        $this->prompts->say('Add these settings where your app runs: '.implode(', ', array_keys($settings)).'.');
        $this->prompts->say('You have the admin tokens already. This is the one ComplyRobin made for this app, shown once:');
        $this->prompts->say('COMPLYROBIN_TOKEN='.$settings['COMPLYROBIN_TOKEN']);

        return true;
    }

    /**
     * The runner's usual test, sent to ComplyRobin with the names the tokens can see, so the lists there are filled.
     *
     * @param  array<string, string>  $settings
     */
    private function firstCheck(array $settings): void
    {
        $config = Config::fromEnvironment(array_filter([
            'COMPLYROBIN_TOKEN' => $settings['COMPLYROBIN_TOKEN'],
            'COMPLYROBIN_API_URL' => $this->apiUrl,
            'OPENAI_ADMIN_KEY' => $settings['COMPLYROBIN_OPENAI_ADMIN_KEY'] ?? null,
            'LARAVEL_CLOUD_API_TOKEN' => $settings['COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN'] ?? null,
        ]));

        try {
            $checker = Factory::checker($config, $this->http);
            $results = $checker->run();
            Factory::complyRobin($config, $this->http)->sendCheck($results, $checker->inventory());
            $this->prompts->say(Checker::healthy($results)
                ? 'ComplyRobin now shows this app as connected, with the lists you pick from.'
                : 'ComplyRobin shows this app as connected, but one of the tokens failed its test. See the Rotation runners page.');
        } catch (Throwable $exception) {
            $this->prompts->say('The first test didn\'t reach ComplyRobin ('.$this->safe($exception->getMessage()).'). The app sends it again at its first check-in.');
        }
    }

    /**
     * Asks for a token without showing it and tests it, up to three times. Null when the person leaves it empty.
     *
     * @param  Closure(string): void  $test
     */
    private function testedToken(string $label, Closure $test): ?string
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $token = trim($this->prompts->secret("{$label} (hidden as you type; leave empty to skip)"));

            if ($token === '') {
                break;
            }

            $this->secrets[] = $token;

            try {
                $test($token);
                $this->prompts->say("The {$label} works.");

                return $token;
            } catch (Throwable $exception) {
                $this->prompts->say("That {$label} didn't work: ".$this->safe($exception->getMessage()));
            }
        }

        $this->prompts->say("Skipped the {$label}. You can run this command again later.");

        return null;
    }

    /**
     * @param  list<array{id: string, name: string}>  $items
     */
    private function pick(string $question, array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        if (count($items) === 1) {
            $this->prompts->say("{$question} {$items[0]['name']} (the only one).");

            return $items[0]['id'];
        }

        $chosen = $this->prompts->choose($question, array_column($items, 'name'));

        return ($items[$chosen] ?? $items[0])['id'];
    }

    private function address(string $endpoint): string
    {
        return rtrim($this->apiUrl, '/').'/runner/'.$endpoint;
    }

    private function safe(string $message): string
    {
        return Redact::text($message, 300, $this->secrets);
    }
}
