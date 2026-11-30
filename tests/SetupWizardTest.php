<?php

namespace Bramato\VoiceAgent\Tests;

use Bramato\VoiceAgent\Contracts\AgentProfileResolver;
use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Jobs\DialNotification;
use Bramato\VoiceAgent\Setup\SetupStore;
use Bramato\VoiceAgent\Support\Configuration;
use Bramato\VoiceAgent\Support\IncomingCalls;
use Bramato\VoiceAgent\VoiceAgent;
use Bramato\VoiceAgent\VoiceAgentServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase;

final class SetupWizardTest extends TestCase
{
    private const ENDPOINT = '/api/voice-agent/setup';
    private const DID = '+390550011111';
    private const PHONE_URL = 'https://api.elevenlabs.io/v1/convai/phone-numbers/phone_setup';
    private const WEBHOOKS_URL = 'https://api.elevenlabs.io/v1/workspace/webhooks';
    private const CREATE_URL = 'https://api.elevenlabs.io/v1/convai/agents/create';

    protected function getPackageProviders($app): array
    {
        return [VoiceAgentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $database = getenv('VOICE_AGENT_TEST_DB');
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('s', 32)),
            'database.default' => $database ? 'mysql' : 'testing',
            'database.connections.mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => $database,
                'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => 'va_'.bin2hex(random_bytes(4)).'_', 'prefix_indexes' => true,
            ],
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'voice-agent.setup.public_url' => 'https://voice.example.com',
            'voice-agent.outbound_enabled' => true,
            'voice-agent.policy.start' => '00:00',
            'voice-agent.policy.end' => '23:59',
            'voice-agent.recipients.application.owner' => [
                'number' => '+393200001111', 'verified' => true, 'purposes' => ['self', 'briefing'],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(__DIR__.'/../database/migrations/*.php') as $migration) {
            (require $migration)->up();
        }
        Gate::define('voice-agent.manage-setup', fn (GenericUser $user, string $tenant) => $user->getAuthIdentifier() === 'owner'
            && in_array($tenant, ['application', 'second', 'third'], true));
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-30 11:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse(glob(__DIR__.'/../database/migrations/*.php')) as $migration) {
            (require $migration)->down();
        }

        parent::tearDown();
    }

    public function testTheWizardRequiresHostAuthorizationAndRejectsStaleOrInvalidValues(): void
    {
        $this->resume()->assertUnauthorized();
        $this->actAs('member');
        $this->resume()->assertForbidden();
        $this->assertDatabaseCount('voice_agent_setups', 0);

        $this->actAs();
        $initial = $this->resume()->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('step.key', 'purpose')->json();
        $this->submit($initial, ['provider' => 'unknown'])->assertUnprocessable()
            ->assertJsonPath('step.key', 'purpose')->assertJsonStructure(['errors' => ['provider']]);
        $this->submit($initial, ['provider' => 'openai_live', 'direction' => 'inbound'])->assertOk()
            ->assertJsonPath('step.key', 'line');
        $this->submit($initial, ['provider' => 'elevenlabs'])->assertConflict()->assertJsonPath('step.key', 'line');

        config()->set('voice-agent.single_tenant', 'second');
        $another = $this->resume()->assertOk()->assertJsonPath('step.key', 'purpose')->json();
        $this->assertNotSame($initial['id'], $another['id']);
        $this->submit($initial, ['provider' => 'elevenlabs'])->assertConflict()->assertJsonPath('id', $another['id']);
        $this->assertDatabaseCount('voice_agent_setups', 2);
    }

    public function testOpenAiSetupPersistsOnlyOnPublicationAndTheNormalCallPathUsesTheSavedConfiguration(): void
    {
        $this->actAs();
        $step = $this->move($this->resume()->json(), ['provider' => 'openai_live', 'direction' => 'both']);
        $step = $this->move($step, [
            'did' => self::DID, 'sip_url' => 'sips:trunk.example.com:5061', 'sip_username' => 'sip_account', 'sip_password' => 'hidden-carrier-password',
        ]);
        $provider = [
            'api_key' => 'hidden-openai-key', 'project_id' => 'proj_nora', 'webhook_secret' => 'whsec_'.base64_encode('hidden-webhook-secret'),
        ];
        $step = $this->move($step, $provider);
        $back = $this->postJson(self::ENDPOINT, ['action' => 'back', 'id' => $step['id'], 'step' => $step['step']['key'], 'revision' => $step['revision']])
            ->assertOk()->assertJsonPath('step.key', 'provider')
            ->assertDontSee($provider['api_key'])->assertDontSee($provider['webhook_secret'])->json();
        $this->assertTrue(collect($back['step']['fields'])->firstWhere('key', 'api_key')['configured']);

        $step = $this->move($back, ['project_id' => 'proj_nora']);
        $step = $this->move($step, ['name' => 'Nora segreteria', 'first_message' => 'Salve, sono Nora.']);
        $step = $this->move($step, ['name' => 'Nora callback', 'voice' => 'cedar', 'language' => 'en', 'max_duration_seconds' => 210]);
        $step = $this->move($step, ['urgent_callback' => true]);
        $this->assertSame('review', $step['step']['key']);
        $this->assertNotNull($step['details']['callback_url']);
        $this->assertNull(app(SetupStore::class)->forTenant('application'));

        $complete = $this->submit($step, ['confirm' => true])->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('installation.outbound_enabled', true)->assertJsonPath('installation.self_recipient_verified', true)
            ->assertJsonPath('installation.live_call_verified', false)->assertDontSee($provider['api_key'])->json();
        $this->submit($step, ['confirm' => true])->assertOk()->assertJsonPath('installation.line_id', $complete['installation']['line_id']);
        $this->assertStringNotContainsString('hidden-', DB::table('voice_agent_setups')->value('data'));

        $settings = app(Configuration::class)->resolve('application', 'owner_briefing', 'self');
        $this->assertSame(210, $settings['duration']);
        $this->assertSame('cedar', $settings['voice']);
        $this->assertSame('Salve, sono Nora.', app(AgentProfileResolver::class)->profile('application', 'receptionist')['first_message']);
        $account = $complete['installation']['voice_account_id'];
        $incoming = app(IncomingCalls::class)->inbound('openai_live', $account, ['remote_id' => 'live_nora']);
        $this->assertSame('application', $incoming->tenant);

        Http::fake(['api.openai.com/v1/live/sessions' => Http::response(['session' => ['id' => 'live_out']])]);
        $request = VoiceAgent::requestSelfCall('owner_briefing', 'owner', 'setup-first-call');
        app()->call([(new DialNotification($request)), 'handle']);

        Http::assertSent(fn (Request $request) => $request->hasHeader('OpenAI-Project', 'proj_nora')
            && str_contains($request['session']['instructions'], 'language (en)')
            && $request['transport']['trunk']['caller_number'] === self::DID
            && $request['transport']['trunk']['auth']['password'] === 'hidden-carrier-password');
        $this->assertSame('submitted', VoiceAgent::status($request)['calls'][0]['status']);
    }

    public function testWizardReservesTheInboundDidAcrossTenants(): void
    {
        $this->actAs();
        $first = $this->openAiInboundReview();
        $this->submit($first, ['confirm' => true])->assertOk()->assertJsonPath('status', 'completed');

        config()->set('voice-agent.single_tenant', 'second');
        $second = $this->openAiInboundReview();
        $this->submit($second, ['confirm' => true])->assertConflict()->assertJsonPath('step.key', 'review');
        $this->assertNull(app(SetupStore::class)->forTenant('second'));
        config()->set('voice-agent.single_tenant', 'third');
        $third = $this->openAiInboundReview('+390550022222');
        $this->submit($third, ['confirm' => true])->assertConflict()->assertJsonPath('step.key', 'review');
        $this->assertNull(app(SetupStore::class)->forTenant('third'));
    }

    public function testElevenLabsCreatesTheAgentWithToolsAndConnectsAnUnassignedLine(): void
    {
        $this->actAs();
        $step = $this->elevenLabsReview('inbound');
        $phone = $this->phone();
        Http::fake([
            self::PHONE_URL => Http::sequence()->push($phone)->push($phone)->push($phone + ['assigned_agent' => ['agent_id' => 'agent_nora']]),
            self::WEBHOOKS_URL => Http::response($this->webhooks($step['details']['callback_url'])),
            self::CREATE_URL => Http::response(['agent_id' => 'agent_nora']),
        ]);

        $step = $this->move($step, ['confirm' => true]);
        $this->assertSame('verify_elevenlabs', $step['step']['key']);
        $step = $this->move($step);
        $this->assertSame('create_receptionist', $step['step']['key']);
        $step = $this->move($step, ['confirm' => true]);
        $this->assertSame('connect_line', $step['step']['key']);
        $this->assertNull(app(SetupStore::class)->forTenant('application'));
        $complete = $this->submit($step, ['confirm' => true])->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('installation.profiles.0.provider_agent_id', 'agent_nora')->json();

        Http::assertSent(fn (Request $request) => $request->url() === self::CREATE_URL
            && $request['platform_settings']['privacy']['record_voice'] === false
            && $request['platform_settings']['workspace_overrides']['webhooks']['post_call_webhook_id'] === 'webhook_setup'
            && $request['conversation_config']['agent']['prompt']['tools'][1]['name'] === 'save_message');
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['agent_id'] === 'agent_nora');
        $alias = $complete['installation']['voice_account_id'];
        $voice = app(VoiceConfigurationResolver::class)->account('voice', $alias);
        $token = $voice['tool_secrets']['agent_nora'];
        $this->assertStringNotContainsString($token, json_encode($complete));

        $this->postJson('/webhooks/voice-agent/elevenlabs/'.$alias.'/tools/receptionist/save_message', [
            'conversation_id' => 'conv_new', 'sip_call_id' => 'sip_new', 'called' => self::DID,
            'arguments' => ['name' => 'Sofia', 'number' => '+393200000000', 'summary' => 'Un aggiornamento', 'urgent' => false, 'confirmed' => true],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('saved', true);
        $this->assertDatabaseHas('voice_messages', ['tenant' => 'application', 'owner' => 'owner']);
    }

    public function testElevenLabsAmbiguousCreateCanRecoverWithoutCreatingTheAgentAgain(): void
    {
        $this->actAs();
        $step = $this->elevenLabsReview('outbound');
        $remoteName = null;
        Http::fake([
            self::PHONE_URL => Http::response($this->phone()),
            self::WEBHOOKS_URL => Http::response($this->webhooks($step['details']['callback_url'])),
            self::CREATE_URL => function (Request $request) use (&$remoteName) {
                $remoteName = $request['name'];

                return Http::response([], 504);
            },
            'https://api.elevenlabs.io/v1/convai/agents/agent_recovered' => function () use (&$remoteName) {
                return Http::response(['name' => $remoteName, 'agent_id' => 'agent_recovered']);
            },
        ]);
        $verify = $this->move($step, ['confirm' => true]);
        $create = $this->move($verify);
        $recovery = $this->submit($create, ['confirm' => true])->assertUnprocessable()
            ->assertJsonPath('status', 'needs_attention')->assertJsonPath('issue.code', 'remote_result_unknown')
            ->assertJsonPath('step.fields.0.key', 'agent_id')->json();
        $this->assertSame($remoteName, $recovery['details']['provider_agent_name']);
        $this->submit($create, ['confirm' => true])->assertConflict();
        $this->submit($recovery, ['agent_id' => 'agent_recovered'])->assertOk()
            ->assertJsonPath('installation.profiles.0.provider_agent_id', 'agent_recovered');

        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function testElevenLabsWillNotReplaceAnAlreadyAssignedAgent(): void
    {
        $this->actAs();
        $step = $this->elevenLabsReview('inbound');
        Http::fake([self::PHONE_URL => Http::response($this->phone() + ['assigned_agent' => ['agent_id' => 'agent_existing']])]);
        $verify = $this->move($step, ['confirm' => true]);
        $this->submit($verify)->assertUnprocessable()->assertJsonPath('issue.code', 'phone_already_assigned');
        Http::assertSentCount(1);
        $this->assertNull(app(SetupStore::class)->forTenant('application'));
    }

    private function resume(): TestResponse
    {
        return $this->call('POST', self::ENDPOINT, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], '{}');
    }

    private function submit(array $setup, array $values = []): TestResponse
    {
        return $this->postJson(self::ENDPOINT, [
            'action' => 'submit', 'id' => $setup['id'], 'step' => $setup['step']['key'], 'revision' => $setup['revision'], 'values' => (object) $values,
        ]);
    }

    private function move(array $setup, array $values = []): array
    {
        return $this->submit($setup, $values)->assertOk()->json();
    }

    private function openAiInboundReview(string $did = self::DID): array
    {
        $step = $this->move($this->resume()->json(), ['direction' => 'inbound']);
        $step = $this->move($step, ['did' => $did]);
        $step = $this->move($step, [
            'api_key' => 'fake-openai-key', 'project_id' => 'proj_nora', 'webhook_secret' => 'whsec_'.base64_encode('setup-secret'),
        ]);

        return $this->move($step);
    }

    private function elevenLabsReview(string $direction): array
    {
        $step = $this->move($this->resume()->json(), ['provider' => 'elevenlabs', 'direction' => $direction]);
        $this->assertNotContains('sip_password', array_column($step['step']['fields'], 'key'));
        $step = $this->move($step, ['did' => self::DID]);
        $step = $this->move($step, [
            'api_key' => 'fake-eleven-key', 'phone_id' => 'phone_setup', 'webhook_id' => 'webhook_setup',
            'webhook_secret' => 'fake-webhook-secret',
        ]);
        $step = $this->move($step, ['name' => 'Nora']);

        return $direction === 'outbound' ? $this->move($step) : $step;
    }

    private function phone(): array
    {
        return [
            'provider' => 'sip_trunk', 'phone_number' => self::DID,
            'inbound_trunk' => ['transport' => 'tls'], 'outbound_trunk' => ['transport' => 'tls'],
        ];
    }

    private function webhooks(string $callback): array
    {
        return ['webhooks' => [[
            'webhook_id' => 'webhook_setup', 'webhook_url' => $callback, 'auth_type' => 'hmac',
            'is_disabled' => false, 'is_auto_disabled' => false,
        ]]];
    }

    private function actAs(string $id = 'owner'): void
    {
        $this->actingAs(new GenericUser(['id' => $id]));
    }
}
