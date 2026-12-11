<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Laravel;

use ComplyRobin\Runner\Config;
use ComplyRobin\Runner\Forge\EnvFile;
use ComplyRobin\Runner\Http\CurlHttpClient;
use ComplyRobin\Runner\Setup\Installer;
use Illuminate\Console\Command;

/**
 * `php artisan complyrobin:install`: the guided setup, run once on your own computer. It links the app to
 * ComplyRobin, asks for your admin tokens, and saves them into your own Laravel Cloud environment or .env.
 */
final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'complyrobin:install {--no-browser : Print the approval address instead of opening it}';

    /** @var string */
    protected $description = 'Set up automatic key rotation with ComplyRobin';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->line('Run this on your own computer, in a terminal: it asks a few questions and opens your browser.');

            return Installer::FAILED;
        }

        $config = $this->laravel['config'];
        $apiUrl = $config->get('complyrobin-runner.api_url');
        $name = $config->get('app.name');
        $envPath = $this->laravel->environmentFilePath();

        $installer = new Installer(
            http: new CurlHttpClient,
            prompts: new CommandPrompts($this),
            appName: mb_substr(is_string($name) && trim($name) !== '' ? trim($name) : 'Laravel app', 0, 60),
            apiUrl: is_string($apiUrl) && trim($apiUrl) !== '' ? trim($apiUrl) : Config::DEFAULT_API_URL,
            openBrowser: $this->option('no-browser') ? null : self::openBrowser(...),
            writeEnv: is_file($envPath) && is_writable($envPath) ? static function (array $settings) use ($envPath): bool {
                $content = (string) file_get_contents($envPath);

                foreach ($settings as $setting => $value) {
                    $content = EnvFile::set($content, $setting, $value);
                }

                return file_put_contents($envPath, $content, LOCK_EX) !== false;
            } : null,
        );

        return $installer->run();
    }

    /**
     * Opens the approval page in the default browser. The address is printed as well, so nothing depends on this.
     */
    private static function openBrowser(string $url): void
    {
        if (! str_starts_with($url, 'https://') || ! function_exists('exec')) {
            return;
        }

        $command = match (PHP_OS_FAMILY) {
            'Darwin' => 'open',
            'Windows' => 'start ""',
            default => 'xdg-open',
        };

        @exec($command.' '.escapeshellarg($url).(PHP_OS_FAMILY === 'Windows' ? '' : ' > /dev/null 2>&1 &'));
    }
}
