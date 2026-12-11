<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Tests\Unit;

use ComplyRobin\Runner\Http\Request;
use ComplyRobin\Runner\Http\Response;
use ComplyRobin\Runner\Setup\Installer;
use ComplyRobin\Runner\Tests\Fakes\FakeHttpClient;
use ComplyRobin\Runner\Tests\Fakes\FakePrompts;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private const string TOKEN = 'crr_0193c0de00007000800000000000000c_cccccccccccccccccccccccccccccccccccccccccccccccc';

    private const string OPENAI = 'sk-admin-Zx81kQmP4vTn7LwA';

    private const string CLOUD = 'lc-Yt52HbNc9sRe3KdF';

    /** @var list<array<string, string>> */
    private array $writtenToEnv = [];

    /** @var list<string> */
    private array $opened = [];

    #[Test]
    public function it_links_the_app_tests_the_tokens_and_saves_them_sealed_into_the_laravel_cloud_environment(): void
    {
        $http = $this->http();
        $prompts = new FakePrompts(secrets: [self::OPENAI, self::CLOUD], confirms: [true, true], choices: [1]);

        $this->assertSame(Installer::OK, $this->installer($http, $prompts)->run());

        $this->assertSame(['name' => 'Shop'], $http->sentTo('POST', '/runner/links')[0]->json);
        $this->assertSame(['https://app.complyrobin.com/link?code=BCDF-GHJK'], $this->opened);
        $this->assertStringContainsString('BCDF-GHJK', $prompts->output());
        $this->assertStringContainsString('Linked to Acme.', $prompts->output());
        $this->assertContains('Which application is this project? [Blog, Shop]', $prompts->asked);

        $created = array_values(array_filter($http->sentTo('POST', '/api/secrets'), static fn (Request $request): bool => str_ends_with($request->url, '/api/secrets')));
        $this->assertSame(['COMPLYROBIN_TOKEN', 'COMPLYROBIN_OPENAI_ADMIN_KEY', 'COMPLYROBIN_LARAVEL_CLOUD_ENVIRONMENT'], array_map(static fn (Request $request): string => $request->json['key'], $created));
        $this->assertSame('COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN', $http->sentTo('PATCH', '/api/secrets/sec-old')[0]->json['key']);
        $this->assertSame(['secrets' => ['sec-new', 'sec-new', 'sec-new']], $http->sentTo('POST', '/environments/env-2/secrets')[0]->json);

        foreach ([...$created, ...$http->sentTo('PATCH', '/api/secrets/')] as $request) {
            foreach ([self::TOKEN, self::OPENAI, self::CLOUD] as $secret) {
                $this->assertStringNotContainsString($secret, (string) json_encode($request->json));
            }
        }

        $this->assertCount(1, $http->sentTo('POST', '/runner/checks'));
        $this->assertStringContainsString('Commit composer.json and composer.lock and deploy.', $prompts->output());
        $this->assertSame([], $this->writtenToEnv);
    }

    #[Test]
    public function it_never_sends_an_admin_token_to_complyrobin_or_prints_one(): void
    {
        $http = $this->http();
        $prompts = new FakePrompts(secrets: [self::OPENAI, self::CLOUD], confirms: [true, true], choices: [1]);

        $this->installer($http, $prompts)->run();

        foreach ($http->sent as $request) {
            if (! str_contains($request->url, 'api.complyrobin.com')) {
                continue;
            }

            $sent = json_encode([$request->headers, $request->json, $request->url]);
            $this->assertStringNotContainsString(self::OPENAI, (string) $sent);
            $this->assertStringNotContainsString(self::CLOUD, (string) $sent);
        }

        foreach ([self::OPENAI, self::CLOUD, self::TOKEN, str_repeat('d', 64)] as $secret) {
            $this->assertStringNotContainsString($secret, $prompts->output());
        }
    }

    #[Test]
    public function it_asks_again_when_a_token_fails_its_test_and_hides_it_from_the_message(): void
    {
        $http = $this->http(FakeHttpClient::json(['error' => ['message' => 'Incorrect API key provided: sk-admin-wrong']], 401));
        $prompts = new FakePrompts(secrets: ['sk-admin-wrong', self::OPENAI, self::CLOUD], confirms: [true, true], choices: [1]);

        $this->assertSame(Installer::OK, $this->installer($http, $prompts)->run());
        $this->assertStringContainsString("That OpenAI admin key didn't work", $prompts->output());
        $this->assertStringNotContainsString('sk-admin-wrong', $prompts->output());
        $this->assertStringContainsString('The OpenAI admin key works.', $prompts->output());
    }

    #[Test]
    public function it_writes_the_settings_to_env_for_an_app_that_is_not_on_laravel_cloud(): void
    {
        $http = $this->http();
        $prompts = new FakePrompts(secrets: [self::OPENAI], confirms: [true, false, true]);

        $this->assertSame(Installer::OK, $this->installer($http, $prompts)->run());
        $this->assertSame([['COMPLYROBIN_TOKEN' => self::TOKEN, 'COMPLYROBIN_OPENAI_ADMIN_KEY' => self::OPENAI]], $this->writtenToEnv);
        $this->assertSame([], $http->sentTo('POST', '/api/secrets'));
        $this->assertStringNotContainsString(self::TOKEN, $prompts->output());
    }

    #[Test]
    public function it_shows_the_complyrobin_token_once_when_there_is_nowhere_to_save_it(): void
    {
        $prompts = new FakePrompts(confirms: [false, false, false]);

        $this->assertSame(Installer::OK, $this->installer($this->http(), $prompts)->run());
        $this->assertContains('COMPLYROBIN_TOKEN='.self::TOKEN, $prompts->said);
        $this->assertSame([], $this->writtenToEnv);
    }

    #[Test]
    public function it_stops_when_the_code_expires_before_anyone_allows_it(): void
    {
        $http = (new FakeHttpClient)
            ->on('POST /runner/links/token', FakeHttpClient::json(['status' => 'pending'], 202), FakeHttpClient::json(['message' => 'This link has expired or was already used. Run the setup command again.'], 404))
            ->on('POST /runner/links', $this->started());
        $prompts = new FakePrompts;

        $this->assertSame(Installer::FAILED, $this->installer($http, $prompts)->run());
        $this->assertStringContainsString('The code expired or was already used.', $prompts->output());
        $this->assertSame([], $prompts->asked);
    }

    #[Test]
    public function it_refuses_a_token_that_is_not_a_runner_token(): void
    {
        $http = (new FakeHttpClient)
            ->on('POST /runner/links/token', FakeHttpClient::json(['status' => 'linked', 'token' => 'not-a-token']))
            ->on('POST /runner/links', $this->started());

        $this->assertSame(Installer::FAILED, $this->installer($http, new FakePrompts)->run());
    }

    private function installer(FakeHttpClient $http, FakePrompts $prompts): Installer
    {
        return new Installer(
            http: $http,
            prompts: $prompts,
            appName: 'Shop',
            openBrowser: function (string $url): void {
                $this->opened[] = $url;
            },
            writeEnv: function (array $settings): bool {
                $this->writtenToEnv[] = $settings;

                return true;
            },
            sleep: static function (int $seconds): void {},
        );
    }

    private function started(): Response
    {
        return FakeHttpClient::json([
            'user_code' => 'BCDF-GHJK',
            'device_secret' => str_repeat('d', 64),
            'verification_url' => 'https://app.complyrobin.com/link?code=BCDF-GHJK',
            'expires_in' => 600,
            'interval' => 3,
        ], 201);
    }

    /**
     * Every service answering well. OpenAI gives the answers passed in first.
     */
    private function http(Response ...$openAiFirst): FakeHttpClient
    {
        return (new FakeHttpClient)
            ->on('GET /organization/projects', ...$openAiFirst, ...[FakeHttpClient::json(['data' => []])])
            ->on('POST /runner/links/token', FakeHttpClient::json(['status' => 'pending'], 202), FakeHttpClient::json(['status' => 'linked', 'token' => self::TOKEN, 'runner' => 'Shop', 'organisation' => 'Acme']))
            ->on('POST /runner/links', $this->started())
            ->on('POST /runner/checks', FakeHttpClient::json(['recorded' => true]))
            ->on('GET /secrets/public-key', FakeHttpClient::json(['data' => ['id' => 'kp', 'attributes' => ['public_key' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair()))]]]))
            ->on('GET /api/applications/app-2/environments', FakeHttpClient::json([
                'data' => [['id' => 'env-2', 'type' => 'environments', 'attributes' => ['name' => 'production'], 'relationships' => ['secrets' => ['data' => [['type' => 'secrets', 'id' => 'sec-old']]]]]],
                'included' => [['type' => 'secrets', 'id' => 'sec-old', 'attributes' => ['key' => 'COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN']]],
            ]))
            ->on('GET /api/applications/app-1/environments', FakeHttpClient::json(['data' => []]))
            ->on('GET /api/applications', FakeHttpClient::json(['data' => [['id' => 'app-1', 'attributes' => ['name' => 'Blog']], ['id' => 'app-2', 'attributes' => ['name' => 'Shop']]]]))
            ->on('GET /api/environments/env-2', FakeHttpClient::json([
                'data' => ['id' => 'env-2', 'type' => 'environments', 'relationships' => ['secrets' => ['data' => [['type' => 'secrets', 'id' => 'sec-old']]]]],
                'included' => [['type' => 'secrets', 'id' => 'sec-old', 'attributes' => ['key' => 'COMPLYROBIN_LARAVEL_CLOUD_API_TOKEN']]],
            ]))
            ->on('POST /environments/env-2/secrets', FakeHttpClient::json(['data' => []]))
            ->on('POST /api/secrets', FakeHttpClient::json(['data' => ['id' => 'sec-new']], 201))
            ->on('PATCH /api/secrets/sec-old', FakeHttpClient::json(['data' => ['id' => 'sec-old']]));
    }
}
