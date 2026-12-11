<?php

declare(strict_types=1);

namespace ComplyRobin\Runner\Tests\Unit;

use ComplyRobin\Runner\Checker;
use ComplyRobin\Runner\ComplyRobin\ComplyRobinClient;
use ComplyRobin\Runner\Http\Request;
use ComplyRobin\Runner\Http\Response;
use ComplyRobin\Runner\LaravelCloud\LaravelCloudClient;
use ComplyRobin\Runner\LaravelCloud\LaravelCloudDestination;
use ComplyRobin\Runner\OpenAi\OpenAiClient;
use ComplyRobin\Runner\OpenAi\OpenAiSource;
use ComplyRobin\Runner\OwnApp;
use ComplyRobin\Runner\Rotator;
use ComplyRobin\Runner\Runner;
use ComplyRobin\Runner\Tests\Fakes\FakeHttpClient;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RunnerTest extends TestCase
{
    private const string RUNNER_TOKEN = 'crr_0193c0de00007000800000000000000a_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string RUN = '0193c0de-0000-7000-8000-000000000001';

    private FakeHttpClient $http;

    private string $newKey;

    private string $secretKey;

    /** @var list<string> */
    private array $output = [];

    protected function setUp(): void
    {
        $this->newKey = 'sk-svcacct-'.str_repeat('Ab3xYz9Q', 8).'WXYZ';
        $keyPair = sodium_crypto_box_keypair();
        $this->secretKey = $keyPair;  // crypto_box_seal_open takes the whole key pair

        $this->http = (new FakeHttpClient)
            ->on('POST /runner/claims', FakeHttpClient::json(['jobs' => [$this->job()]]), FakeHttpClient::json(['jobs' => []]))
            ->on('POST /runner/reports', FakeHttpClient::json(['recorded' => true]))
            ->on('POST /service_accounts/svc_acct_abc/api_keys', fn (Request $request): Response => FakeHttpClient::json([
                'object' => 'organization.project.service_account.api_key',
                'id' => 'key_new',
                'name' => $request->json['name'],
                'value' => $this->newKey,
                'created_at' => 1_763_373_600,
                'expires_at' => isset($request->json['expires_in_seconds']) ? 1_763_373_600 + $request->json['expires_in_seconds'] : null,
            ]))
            ->on('GET /projects/proj_abc/api_keys', FakeHttpClient::json([
                'object' => 'list',
                'data' => [
                    $this->projectKey('key_new', 'svc_acct_abc'),
                    $this->projectKey('key_old', 'svc_acct_abc'),
                    $this->projectKey('key_someone_elses', 'svc_acct_other'),
                    ['id' => 'key_person', 'owner' => ['type' => 'user', 'user' => ['id' => 'user_1']], 'expires_at' => null],
                ],
                'has_more' => false,
                'last_id' => 'key_person',
            ]))
            ->on('POST /projects/proj_abc/api_keys/', FakeHttpClient::json(['id' => 'key_old']))
            ->on('DELETE /projects/proj_abc/api_keys/', FakeHttpClient::json(['deleted' => true]))
            ->on('GET /secrets/public-key', FakeHttpClient::json(['data' => [
                'id' => 'kp-1',
                'type' => 'keyPairs',
                'attributes' => ['public_key' => base64_encode(sodium_crypto_box_publickey($keyPair))],
            ]]))
            ->on('PATCH /secrets/sec-1', FakeHttpClient::json(['data' => ['id' => 'sec-1', 'attributes' => ['key' => 'OPENAI_API_KEY']]]))
            ->on('GET /v1/models', FakeHttpClient::json(['object' => 'list', 'data' => []]))
            ->on('POST /environments/env-1/deployments', FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => 'pending']]]))
            ->on('GET /deployments/dep-1', FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => 'build.running']]]), FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => 'deployment.succeeded']]]));
    }

    #[Test]
    public function it_rotates_a_due_key_and_reports_in_the_agreed_shape(): void
    {
        $this->assertSame(Runner::OK, $this->runner()->run());

        $this->assertSame([
            'run' => self::RUN,
            'outcome' => 'succeeded',
            'rotated_at' => '2026-11-17T10:00:00Z',
            'new_key' => ['id' => 'key_new', 'hint' => 'WXYZ', 'expires_at' => null],
            'old_keys_expire_at' => '2026-11-19T10:00:00Z',
            'deployments' => ['dep-1'],
        ], $this->reports()[0]);
    }

    #[Test]
    public function it_writes_the_key_to_laravel_cloud_sealed_and_redeploys(): void
    {
        $this->runner()->run();

        $patch = $this->http->sentTo('PATCH', '/secrets/sec-1');
        $this->assertCount(1, $patch);
        $this->assertSame('OPENAI_API_KEY', $patch[0]->json['key']);
        $this->assertSame('kp-1', $patch[0]->json['key_pair_id']);
        $this->assertNotSame($this->newKey, $patch[0]->json['value']);
        $this->assertSame($this->newKey, sodium_crypto_box_seal_open(base64_decode($patch[0]->json['value'], true), $this->secretKey));
        $this->assertCount(1, $this->http->sentTo('POST', '/environments/env-1/deployments'));
    }

    #[Test]
    public function it_retires_only_the_other_keys_of_the_credentials_own_service_account(): void
    {
        $this->runner()->run();

        $expired = $this->http->sentTo('POST', '/projects/proj_abc/api_keys/');
        $this->assertCount(1, $expired);
        $this->assertStringEndsWith('/api_keys/key_old', $expired[0]->url);
        $this->assertSame(['expires_in_seconds' => 48 * 3600], $expired[0]->json);
    }

    #[Test]
    public function it_never_sends_the_new_key_to_complyrobin_or_prints_it(): void
    {
        $this->runner()->run();

        foreach ($this->http->sent as $request) {
            if (str_contains($request->url, 'complyrobin')) {
                $this->assertStringNotContainsString($this->newKey, json_encode($request->json));
                $this->assertStringNotContainsString(substr($this->newKey, 0, 20), json_encode($request->json));
            }
        }

        $this->assertStringNotContainsString($this->newKey, implode("\n", $this->output));
        $this->assertStringContainsString('CRD-0042 (OpenAI production key): rotated.', implode("\n", $this->output));
    }

    #[Test]
    public function it_hides_the_new_key_from_ci_logs_as_soon_as_it_exists(): void
    {
        $masked = [];
        $this->runner(mask: function (string $value) use (&$masked): void {
            $masked[] = $value;
        })->run();

        $this->assertSame([$this->newKey], $masked);
    }

    #[Test]
    public function it_asks_openai_for_a_key_that_expires_when_the_credential_has_a_lifetime(): void
    {
        $this->http = $this->withFirstClaim($this->job(['source' => ['key_lifetime_days' => 90]]));

        $this->runner()->run();

        $this->assertSame(90 * 86400, $this->http->sentTo('POST', '/service_accounts/svc_acct_abc/api_keys')[0]->json['expires_in_seconds']);
        $this->assertSame(gmdate('Y-m-d\\TH:i:s\\Z', 1_763_373_600 + 90 * 86400), $this->reports()[0]['new_key']['expires_at']);
    }

    #[Test]
    public function it_reports_a_failed_push_deletes_the_unused_key_and_keeps_the_old_one(): void
    {
        $this->http = $this->replace('PATCH /secrets/sec-1', FakeHttpClient::json(['message' => 'The given data was invalid.'], 422));

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner()->run());

        $report = $this->reports()[0];
        $this->assertSame('failed', $report['outcome']);
        $this->assertSame('push', $report['step']);
        $this->assertSame('Could not update the Laravel Cloud secret OPENAI_API_KEY. Laravel Cloud answered 422. The given data was invalid.', $report['message']);
        $this->assertCount(1, $this->http->sentTo('DELETE', '/api_keys/key_new'));
        $this->assertSame([], $this->http->sentTo('POST', '/deployments'));
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_keeps_the_old_keys_working_when_the_redeploy_fails(): void
    {
        $this->http = $this->replace('POST /environments/env-1/deployments', FakeHttpClient::json(['message' => 'Server Error'], 500));

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner()->run());

        $this->assertSame('deploy', $this->reports()[0]['step']);
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_reports_a_failed_mint_without_touching_laravel_cloud(): void
    {
        $this->http = $this->replace('POST /service_accounts/svc_acct_abc/api_keys', FakeHttpClient::json(['error' => ['message' => 'Service account not found.']], 404));

        $this->runner()->run();

        $this->assertSame(['run' => self::RUN, 'outcome' => 'failed', 'step' => 'mint', 'message' => 'Could not make a new key. OpenAI answered 404. Service account not found.'], $this->reports()[0]);
        $this->assertSame([], $this->http->sentTo('PATCH', '/secrets/'));
    }

    #[Test]
    public function it_refuses_a_destination_it_does_not_know_before_making_a_key(): void
    {
        $this->http = $this->withFirstClaim($this->job(['destinations' => [['type' => 'netlify', 'secret_name' => 'KEY']]]));

        $this->runner()->run();

        $this->assertSame('push', $this->reports()[0]['step']);
        $this->assertStringContainsString("can't update netlify secrets yet", $this->reports()[0]['message']);
        $this->assertSame([], $this->http->sentTo('POST', '/service_accounts/'));
    }

    #[Test]
    public function it_says_which_destination_access_is_missing(): void
    {
        $this->http = $this->withFirstClaim($this->job(['destinations' => [['type' => 'forge', 'organisation' => 'acme', 'server_id' => '1', 'site_id' => '2', 'secret_name' => 'OPENAI_API_KEY', 'redeploy' => true]]]));

        $this->runner()->run();

        $this->assertSame('The runner has no Forge access. Set FORGE_API_TOKEN.', $this->reports()[0]['message']);
    }

    #[Test]
    public function it_tries_the_new_key_before_handing_it_out_and_deletes_one_that_does_not_work(): void
    {
        $this->http = $this->replace('GET /v1/models', FakeHttpClient::json(['error' => ['message' => 'Incorrect API key provided.']], 401));

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner()->run());

        $report = $this->reports()[0];
        $this->assertSame('verify', $report['step']);
        $this->assertStringStartsWith('OpenAI made a new key, but it did not work when the runner tried it, so it was deleted again. The old key keeps working.', $report['message']);
        $this->assertCount(6, $this->http->sentTo('GET', '/v1/models'), 'Tried once, then after each wait.');
        $this->assertCount(1, $this->http->sentTo('DELETE', '/api_keys/key_new'));
        $this->assertSame([], $this->http->sentTo('PATCH', '/secrets/'));
    }

    #[Test]
    public function it_accepts_a_new_key_whose_service_account_may_not_list_models(): void
    {
        $this->http = $this->replace('GET /v1/models', FakeHttpClient::json(['error' => ['message' => 'Insufficient permissions.']], 403));

        $this->assertSame(Runner::OK, $this->runner()->run());
    }

    #[Test]
    public function it_waits_for_the_redeploy_to_finish_before_retiring_the_old_keys(): void
    {
        $this->runner()->run();

        $sent = array_map(fn (Request $request): string => $request->method.' '.$request->url, $this->http->sent);
        $lastPoll = max(array_keys(array_filter($sent, fn (string $line): bool => str_contains($line, 'GET https://cloud.laravel.com/api/deployments/dep-1'))));
        $retire = array_key_first(array_filter($sent, fn (string $line): bool => str_starts_with($line, 'POST') && str_contains($line, '/projects/proj_abc/api_keys/key_old')));

        $this->assertCount(2, $this->http->sentTo('GET', '/deployments/dep-1'));
        $this->assertLessThan($retire, $lastPoll);
        $this->assertContains('Waiting for Laravel Cloud environment env-1 to finish deploying.', $this->output);
    }

    #[Test]
    public function it_keeps_the_old_keys_when_the_redeploy_fails_to_finish(): void
    {
        $this->http = $this->replace('GET /deployments/dep-1', FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => 'build.failed', 'failure_reason' => 'composer install failed.']]]));

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner()->run());

        $this->assertSame([
            'run' => self::RUN,
            'outcome' => 'failed',
            'step' => 'deploy',
            'message' => 'The new key is saved, but redeploying Laravel Cloud environment env-1 failed, so the app still uses the old key. The old key keeps working and was not retired. composer install failed.',
        ], $this->reports()[0]);
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_stops_waiting_for_a_redeploy_that_never_finishes(): void
    {
        $this->http = $this->replace('GET /deployments/dep-1', FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => 'build.running']]]));

        $this->runner()->run();

        $this->assertSame('deploy', $this->reports()[0]['step']);
        $this->assertStringContainsString('was still going after 20 minutes', $this->reports()[0]['message']);
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_tells_complyrobin_the_key_is_saved_before_it_waits_for_the_redeploy(): void
    {
        $this->runner()->run();

        $this->assertSame([[
            'run' => self::RUN,
            'outcome' => 'deploying',
            'waiting' => true,
            'rotated_at' => '2026-11-17T10:00:00Z',
            'new_key' => ['id' => 'key_new', 'hint' => 'WXYZ', 'expires_at' => null],
            'deploying' => [['type' => 'laravel_cloud', 'target' => 'env-1', 'id' => 'dep-1']],
            'confirm' => [['type' => 'laravel_cloud', 'target' => 'env-1', 'setting' => 'OPENAI_API_KEY', 'ends_with' => 'WXYZ']],
        ]], $this->progressReports());
        $this->assertSame(['deploying', 'succeeded'], array_column($this->allReports(), 'outcome'));
    }

    #[Test]
    public function it_leaves_the_rest_to_the_next_check_in_when_it_must_not_wait_for_the_redeploy(): void
    {
        $this->assertSame(Runner::OK, $this->runner(waitForDeploys: false)->run());

        $this->assertFalse($this->progressReports()[0]['waiting']);
        $this->assertSame([], $this->reports());
        $this->assertSame([], $this->http->sentTo('GET', '/deployments/dep-1'));
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
        $this->assertStringContainsString('The old keys are retired at a later check-in', implode("\n", $this->output));
    }

    #[Test]
    public function it_waits_after_all_when_complyrobin_does_not_take_the_progress_report(): void
    {
        $this->http = $this->replace('POST /runner/reports', FakeHttpClient::json(['message' => 'The outcome is invalid.'], 422), FakeHttpClient::json(['recorded' => true]));

        $this->assertSame(Runner::OK, $this->runner(waitForDeploys: false)->run());

        $this->assertSame('succeeded', $this->reports()[0]['outcome']);
        $this->assertCount(1, $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_finishes_a_rotation_an_earlier_check_in_started(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->deploymentIs('deployment.succeeded');

        $this->assertSame(Runner::OK, $this->runner(waitForDeploys: false)->run());

        $this->assertSame([[
            'run' => self::RUN,
            'outcome' => 'succeeded',
            'rotated_at' => '2026-11-17T09:50:00Z',
            'new_key' => ['id' => 'key_new', 'hint' => 'WXYZ', 'expires_at' => null],
            'old_keys_expire_at' => '2026-11-19T10:00:00Z',
            'deployments' => ['dep-1'],
        ]], $this->allReports());
        $this->assertSame([], $this->http->sentTo('POST', '/service_accounts/'));
        $this->assertSame([], $this->http->sentTo('PATCH', '/secrets/'));
        $this->assertStringEndsWith('/api_keys/key_old', $this->http->sentTo('POST', '/projects/proj_abc/api_keys/')[0]->url);
    }

    #[Test]
    public function it_retires_nothing_while_the_redeploy_it_is_finishing_is_still_going(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->deploymentIs('build.running');

        $this->assertSame(Runner::OK, $this->runner(waitForDeploys: false)->run());

        $this->assertSame([], $this->allReports());
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_gives_up_on_a_redeploy_that_is_still_going_twenty_minutes_after_it_started(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob(['since' => '2026-11-17T09:39:00Z']));
        $this->deploymentIs('build.running');

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner(waitForDeploys: false)->run());

        $this->assertSame('deploy', $this->reports()[0]['step']);
        $this->assertStringContainsString('was still going after 20 minutes', $this->reports()[0]['message']);
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_keeps_the_old_keys_when_the_redeploy_it_is_finishing_failed(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->deploymentIs('build.failed');

        $this->assertSame(Runner::ROTATION_FAILED, $this->runner(waitForDeploys: false)->run());

        $this->assertSame(['run' => self::RUN, 'outcome' => 'failed', 'step' => 'deploy'], array_diff_key($this->reports()[0], ['message' => true]));
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_keeps_the_old_keys_until_its_own_app_runs_on_the_new_key(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->deploymentIs('deployment.succeeded');
        $setting = 'sk-svcacct-the-old-key-OLD1';
        $ownApp = new OwnApp('env-1', function (string $name) use (&$setting): ?string {
            return $name === 'OPENAI_API_KEY' ? $setting : null;
        });

        $this->runner(waitForDeploys: false, ownApp: $ownApp)->run();

        $this->assertSame([], $this->allReports());
        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));

        $setting = $this->newKey;
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->runner(waitForDeploys: false, ownApp: $ownApp)->run();

        $this->assertSame('succeeded', $this->reports()[0]['outcome']);
        $this->assertCount(1, $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_does_not_judge_another_apps_setting_by_its_own(): void
    {
        $this->http = $this->withFirstClaim($this->finishJob());
        $this->deploymentIs('deployment.succeeded');

        $this->runner(waitForDeploys: false, ownApp: new OwnApp('env-other', static fn (string $name): ?string => 'sk-a-different-apps-key'))->run();

        $this->assertSame('succeeded', $this->reports()[0]['outcome']);
    }

    #[Test]
    public function it_follows_a_deployment_laravel_cloud_queued(): void
    {
        $this->http = $this->replace('POST /environments/env-1/deployments', FakeHttpClient::json(['data' => ['id' => 'qd-1', 'type' => 'queuedDeployments', 'attributes' => ['status' => 'pending']]], 202));
        $this->http->on('GET /queued-deployments/qd-1', FakeHttpClient::json(['data' => ['id' => 'qd-1', 'attributes' => ['status' => 'promoted'], 'relationships' => ['deployment' => ['data' => ['type' => 'deployments', 'id' => 'dep-1']]]]]));

        $this->assertSame(Runner::OK, $this->runner()->run());
        $this->assertSame(['queued:qd-1'], $this->reports()[0]['deployments']);
    }

    #[Test]
    public function it_tests_its_access_when_someone_pressed_test_in_complyrobin(): void
    {
        $this->http = $this->replace('POST /runner/claims', FakeHttpClient::json(['jobs' => [], 'check_requested' => true]));
        $this->http->on('GET /organization/projects/proj_abc/service_accounts', FakeHttpClient::json(['data' => [['id' => 'svc_acct_abc', 'name' => 'ComplyRobin CRD-0042']], 'has_more' => false]))
            ->on('GET /organization/projects', FakeHttpClient::json(['data' => [['id' => 'proj_abc', 'name' => 'Project A']], 'has_more' => false]))
            ->on('POST /runner/checks', FakeHttpClient::json(['recorded' => true]));

        $this->assertSame(Runner::OK, $this->runner()->run());

        $this->assertSame([
            'services' => [['service' => 'OpenAI', 'status' => 'ok', 'message' => 'The access works.']],
            'inventory' => ['openai' => ['projects' => [
                ['id' => 'proj_abc', 'name' => 'Project A', 'service_accounts' => [['id' => 'svc_acct_abc', 'name' => 'ComplyRobin CRD-0042']]],
            ]]],
        ], $this->http->sentTo('POST', '/runner/checks')[0]->json);
    }

    #[Test]
    public function it_makes_a_service_account_for_the_credential_when_there_is_none_yet(): void
    {
        $this->withFirstClaim($this->job(['source' => ['service_account_id' => null, 'service_account_name' => 'ComplyRobin CRD-0042']]));
        $this->http
            ->on('GET /projects/proj_abc/service_accounts', FakeHttpClient::json(['data' => [], 'has_more' => false]), FakeHttpClient::json(['data' => [['id' => 'svc_new', 'name' => 'ComplyRobin CRD-0042']], 'has_more' => false]))
            ->on('POST /projects/proj_abc/service_accounts', FakeHttpClient::json([
                'object' => 'organization.project.service_account',
                'id' => 'svc_new',
                'name' => 'ComplyRobin CRD-0042',
                'role' => 'member',
                'created_at' => 1_763_373_600,
                'api_key' => ['object' => 'organization.project.service_account.api_key', 'id' => 'key_first', 'name' => 'Secret Key', 'value' => $this->newKey, 'created_at' => 1_763_373_600],
            ]));

        $this->assertSame(Runner::OK, $this->runner()->run());

        $this->assertSame(['name' => 'ComplyRobin CRD-0042'], $this->http->sentTo('POST', '/projects/proj_abc/service_accounts')[0]->json);
        $this->assertSame([], $this->http->sentTo('POST', '/api_keys'));
        $report = $this->reports()[0];
        $this->assertSame('key_first', $report['new_key']['id']);
        $this->assertSame(['service_account_id' => 'svc_new'], $report['identity']);
        $this->assertArrayNotHasKey('old_keys_expire_at', $report);
    }

    #[Test]
    public function it_uses_the_projects_service_account_of_that_name_once_it_exists(): void
    {
        $this->withFirstClaim($this->job(['source' => ['service_account_id' => null, 'service_account_name' => 'ComplyRobin CRD-0042']]));
        $this->http->on('GET /projects/proj_abc/service_accounts', FakeHttpClient::json(['data' => [['id' => 'svc_acct_abc', 'name' => 'ComplyRobin CRD-0042']], 'has_more' => false]));

        $this->assertSame(Runner::OK, $this->runner()->run());

        $this->assertCount(1, $this->http->sentTo('POST', '/projects/proj_abc/service_accounts'));
        $this->assertStringEndsWith('/service_accounts/svc_acct_abc/api_keys', $this->http->sentTo('POST', '/projects/proj_abc/service_accounts')[0]->url);
        $this->assertSame(['service_account_id' => 'svc_acct_abc'], $this->reports()[0]['identity']);
        $this->assertStringEndsWith('/api_keys/key_old', $this->http->sentTo('POST', '/projects/proj_abc/api_keys/')[0]->url);
    }

    #[Test]
    public function it_finds_the_laravel_cloud_secret_by_its_name_in_the_environment(): void
    {
        $this->withFirstClaim($this->job(['destinations' => [['type' => 'laravel_cloud', 'secret_name' => 'OPENAI_API_KEY', 'environment_ids' => ['env-1'], 'redeploy' => true]]]));
        $this->http->on('GET /environments/env-1', FakeHttpClient::json([
            'data' => ['id' => 'env-1', 'attributes' => ['name' => 'production'], 'relationships' => ['secrets' => ['data' => [['type' => 'secrets', 'id' => 'sec-1'], ['type' => 'secrets', 'id' => 'sec-2']]]]],
            'included' => [
                ['type' => 'secrets', 'id' => 'sec-1', 'attributes' => ['key' => 'OPENAI_API_KEY']],
                ['type' => 'secrets', 'id' => 'sec-2', 'attributes' => ['key' => 'STRIPE_SECRET']],
            ],
        ]));

        $this->assertSame(Runner::OK, $this->runner()->run());

        $this->assertCount(1, $this->http->sentTo('PATCH', '/secrets/sec-1'));
        $this->assertSame([], $this->http->sentTo('POST', '/api/secrets'));
    }

    #[Test]
    public function it_makes_the_laravel_cloud_secret_and_attaches_it_when_the_environment_has_none(): void
    {
        $this->withFirstClaim($this->job(['destinations' => [['type' => 'laravel_cloud', 'secret_name' => 'OPENAI_API_KEY', 'environment_ids' => ['env-1'], 'redeploy' => true]]]));
        $this->http
            ->on('GET /environments/env-1', FakeHttpClient::json(['data' => ['id' => 'env-1', 'attributes' => ['name' => 'production'], 'relationships' => ['secrets' => ['data' => []]]]]))
            ->on('POST /environments/env-1/secrets', FakeHttpClient::json(['data' => ['id' => 'env-1']]))
            ->on('POST /api/secrets', FakeHttpClient::json(['data' => ['id' => 'sec-9', 'attributes' => ['key' => 'OPENAI_API_KEY']]], 201));

        $this->assertSame(Runner::OK, $this->runner()->run());

        $created = $this->http->sentTo('POST', '/api/secrets');
        $this->assertCount(1, $created);
        $this->assertSame('OPENAI_API_KEY', $created[0]->json['key']);
        $this->assertSame($this->newKey, sodium_crypto_box_seal_open(base64_decode($created[0]->json['value'], true), $this->secretKey));
        $this->assertSame(['secrets' => ['sec-9']], $this->http->sentTo('POST', '/environments/env-1/secrets')[0]->json);
        $this->assertSame([], $this->http->sentTo('PATCH', '/secrets/'));
        $this->assertCount(1, $this->http->sentTo('POST', '/environments/env-1/deployments'));
    }

    #[Test]
    public function it_says_which_access_is_missing_for_a_provider_it_knows(): void
    {
        $this->http = $this->withFirstClaim($this->job(['source' => ['type' => 'aws', 'user_name' => 'complyrobin-crd-0042']]));

        $this->runner()->run();

        $this->assertSame('mint', $this->reports()[0]['step']);
        $this->assertStringStartsWith('The runner has no AWS access. Set AWS_ACCESS_KEY_ID', $this->reports()[0]['message']);
    }

    #[Test]
    public function it_leaves_an_old_key_alone_that_already_expires_sooner(): void
    {
        $soon = (new DateTimeImmutable('2026-11-17T12:00:00Z'))->getTimestamp();
        $this->http = $this->replace('GET /projects/proj_abc/api_keys', FakeHttpClient::json([
            'data' => [$this->projectKey('key_new', 'svc_acct_abc'), $this->projectKey('key_old', 'svc_acct_abc', $soon)],
            'has_more' => false,
        ]));

        $this->runner()->run();

        $this->assertSame([], $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
        $this->assertArrayNotHasKey('old_keys_expire_at', $this->reports()[0]);
    }

    #[Test]
    public function it_follows_every_page_of_project_keys(): void
    {
        $this->http = $this->replace(
            'GET /projects/proj_abc/api_keys',
            FakeHttpClient::json(['data' => [$this->projectKey('key_old', 'svc_acct_abc')], 'has_more' => true, 'last_id' => 'key_old']),
            FakeHttpClient::json(['data' => [$this->projectKey('key_older', 'svc_acct_abc')], 'has_more' => false, 'last_id' => 'key_older']),
        );

        $this->runner()->run();

        $this->assertStringContainsString('after=key_old', $this->http->sentTo('GET', '/projects/proj_abc/api_keys')[1]->url);
        $this->assertCount(2, $this->http->sentTo('POST', '/projects/proj_abc/api_keys/'));
    }

    #[Test]
    public function it_retries_a_report_complyrobin_could_not_take(): void
    {
        $this->http = $this->replace('POST /runner/reports', FakeHttpClient::json(['recorded' => true]), new Response(503, ''), FakeHttpClient::json(['recorded' => true]));

        $this->assertSame(Runner::OK, $this->runner()->run());
        $this->assertCount(2, $this->reports());
    }

    #[Test]
    public function it_resends_only_the_essentials_when_complyrobin_refuses_part_of_a_success(): void
    {
        $this->http = $this->replace('POST /runner/reports', FakeHttpClient::json(['recorded' => true]), FakeHttpClient::json(['message' => 'Invalid.', 'errors' => ['deployments.0' => ['Looks like a key.']]], 422), FakeHttpClient::json(['recorded' => true]));

        $this->assertSame(Runner::OK, $this->runner()->run());
        $this->assertSame(['run', 'outcome', 'rotated_at', 'new_key', 'old_keys_expire_at'], array_keys($this->reports()[1]));
    }

    #[Test]
    public function it_says_so_when_nothing_is_due(): void
    {
        $this->http = $this->replace('POST /runner/claims', FakeHttpClient::json(['jobs' => []]));

        $this->assertSame(Runner::OK, $this->runner()->run());
        $this->assertSame(['Nothing is due for rotation.'], $this->output);
    }

    #[Test]
    public function it_stops_when_complyrobin_refuses_the_token(): void
    {
        $this->http = $this->replace('POST /runner/claims', FakeHttpClient::json(['message' => 'Unauthenticated.'], 401));

        $this->assertSame(Runner::UNREACHABLE, $this->runner()->run());
        $this->assertSame(['Could not check in with ComplyRobin. ComplyRobin answered 401. Unauthenticated.'], $this->output);
    }

    #[Test]
    public function it_sends_the_runner_token_only_to_complyrobin(): void
    {
        $this->runner()->run();

        foreach ($this->http->sent as $request) {
            $carriesToken = str_contains($request->headers['Authorization'] ?? '', self::RUNNER_TOKEN);
            $this->assertSame(str_starts_with($request->url, 'https://api.complyrobin.com/v1/'), $carriesToken, $request->url);
        }
    }

    private function runner(?\Closure $mask = null, bool $waitForDeploys = true, ?OwnApp $ownApp = null): Runner
    {
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-17T10:00:00', new DateTimeZone('UTC'));

        return new Runner(
            new ComplyRobinClient($this->http, 'https://api.complyrobin.com/v1', self::RUNNER_TOKEN),
            new Rotator(['openai' => new OpenAiSource(new OpenAiClient($this->http, 'sk-admin-test'))], ['laravel_cloud' => new LaravelCloudDestination(new LaravelCloudClient($this->http, 'lc-token'))], $clock, $mask, sleep: static function (int $seconds): void {}, progress: function (string $line): void {
                $this->output[] = $line;
            }, ownApp: $ownApp),
            [self::RUNNER_TOKEN],
            function (string $line): void {
                $this->output[] = $line;
            },
            static function (int $seconds): void {},
            new Checker(['OpenAI' => new OpenAiSource(new OpenAiClient($this->http, 'sk-admin-test'))]),
            $waitForDeploys,
        );
    }

    /**
     * The outcomes the runner reported, without the progress reports it sends on the way.
     *
     * @return list<array<string, mixed>>
     */
    private function reports(): array
    {
        return array_values(array_filter($this->allReports(), static fn (array $report): bool => $report['outcome'] !== 'deploying'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function progressReports(): array
    {
        return array_values(array_filter($this->allReports(), static fn (array $report): bool => $report['outcome'] === 'deploying'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allReports(): array
    {
        return array_map(fn (Request $request): array => $request->json, $this->http->sentTo('POST', '/runner/reports'));
    }

    /**
     * A finish job: what ComplyRobin hands back after a progress report.
     *
     * @param  array<string, mixed>  $started
     */
    private function finishJob(array $started = []): array
    {
        return ['action' => 'finish', 'started' => $started + [
            'rotated_at' => '2026-11-17T09:50:00Z',
            'since' => '2026-11-17T09:50:05Z',
            'new_key' => ['id' => 'key_new', 'hint' => 'WXYZ', 'expires_at' => null],
            'deploying' => [['type' => 'laravel_cloud', 'target' => 'env-1', 'id' => 'dep-1']],
            'confirm' => [['type' => 'laravel_cloud', 'target' => 'env-1', 'setting' => 'OPENAI_API_KEY', 'ends_with' => 'WXYZ']],
        ]] + $this->job();
    }

    private function deploymentIs(string $status): void
    {
        $this->http = $this->replace('GET /deployments/dep-1', FakeHttpClient::json(['data' => ['id' => 'dep-1', 'attributes' => ['status' => $status]]]));
    }

    private function replace(string $route, Response ...$answers): FakeHttpClient
    {
        $routes = (new \ReflectionProperty(FakeHttpClient::class, 'routes'))->getValue($this->http);
        $routes[$route] = $answers;
        (new \ReflectionProperty(FakeHttpClient::class, 'routes'))->setValue($this->http, $routes);

        return $this->http;
    }

    private function withFirstClaim(array $job): FakeHttpClient
    {
        return $this->replace('POST /runner/claims', FakeHttpClient::json(['jobs' => [$job]]), FakeHttpClient::json(['jobs' => []]));
    }

    private function job(array $overrides = []): array
    {
        return [
            'run' => self::RUN,
            'credential' => ['reference' => 'CRD-0042', 'name' => 'OpenAI production key'],
            'source' => array_merge(['type' => 'openai', 'project_id' => 'proj_abc', 'service_account_id' => 'svc_acct_abc', 'key_lifetime_days' => null], $overrides['source'] ?? []),
            'destinations' => $overrides['destinations'] ?? [
                ['type' => 'laravel_cloud', 'secret_id' => 'sec-1', 'secret_name' => 'OPENAI_API_KEY', 'environment_ids' => ['env-1'], 'redeploy' => true],
            ],
            'grace_hours' => 48,
        ];
    }

    private function projectKey(string $id, string $serviceAccount, ?int $expiresAt = null): array
    {
        return [
            'object' => 'organization.project.api_key',
            'id' => $id,
            'name' => $id,
            'redacted_value' => 'sk-svc...abcd',
            'owner' => ['type' => 'service_account', 'service_account' => ['id' => $serviceAccount, 'name' => 'ComplyRobin', 'role' => 'member']],
            'owner_project_access' => 'active',
            'expires_at' => $expiresAt,
        ];
    }
}
