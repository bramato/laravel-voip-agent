<?php

namespace Bramato\VoiceAgent\Tests;

use Bramato\VoiceAgent\Contracts\SidebandConnection;
use Bramato\VoiceAgent\DidwwCdr;
use Bramato\VoiceAgent\Drivers\OpenAiEvents;
use Bramato\VoiceAgent\Jobs\DialNotification;
use Bramato\VoiceAgent\Jobs\ProcessWebhook;
use Bramato\VoiceAgent\Jobs\RunTool;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Notifications;
use Bramato\VoiceAgent\Support\SessionLease;
use Bramato\VoiceAgent\ToolRegistry;
use Bramato\VoiceAgent\UsageLedger;
use Bramato\VoiceAgent\VoiceAgent;
use Bramato\VoiceAgent\VoiceAgentServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\TestCase;

final class VoiceAgentTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [VoiceAgentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $database = getenv('VOICE_AGENT_TEST_DB');
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => $database ? 'mysql' : 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'database.connections.mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => $database,
                'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => 'va_'.bin2hex(random_bytes(4)).'_', 'prefix_indexes' => true,
            ],
            'voice-agent.outbound_enabled' => true,
            'voice-agent.shared_line' => '055',
            'voice-agent.policy.start' => '00:00',
            'voice-agent.policy.end' => '23:59',
            'voice-agent.cache_store' => 'array',
            'voice-agent.carrier_accounts' => [
                'platform-didww' => [
                    'sip_url' => 'sips:example.test:5061', 'sip_username' => 'sample', 'sip_password' => 'secret',
                ],
            ],
            'voice-agent.voice_accounts.platform-openai' => [
                'api_key' => 'fake-api-key', 'webhook_secret' => 'whsec_'.base64_encode('signature-test'),
                'driver' => 'openai_live', 'project_id' => 'proj_test', 'model' => 'gpt-live-1.1',
                'delegation_model' => 'gpt-5-mini',
            ],
            'voice-agent.lines.055' => [
                'inbound' => true, 'outbound' => true, 'caller_id' => '+390550001111',
                'ingress' => ['driver' => 'openai_live', 'account' => 'platform-openai'],
                'extensions' => ['101' => 'application'],
            ],
            'voice-agent.tenants.application' => ['owner' => 'owner', 'tariff' => [
                'version' => '2026-11', 'currency' => 'EUR', 'included_seconds' => 30,
                'rates' => ['carrier' => ['billed_seconds' => '0.01']],
            ]],
            'voice-agent.recipients.application.owner' => [
                'number' => '+393200001111', 'purposes' => ['briefing', 'self'], 'verified' => true,
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../database/migrations/2026_11_27_000001_create_voice_agent_tables.php')->up();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-27 11:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        (require __DIR__.'/../database/migrations/2026_11_27_000001_create_voice_agent_tables.php')->down();
        parent::tearDown();
    }

    public function testSignedInboundWebhookDeduplicatesEventsAndTheAcceptDecision(): void
    {
        Http::fake(['api.openai.com/v1/live/sessions/live_test/accept' => Http::response('', 200)]);
        $data = ['type' => 'live.transport.incoming', 'id' => 'event_test', 'data' => [
            'session_id' => 'live_test', 'type' => 'sip',
            'sip_headers' => [['name' => 'From', 'value' => '<sip:+393201234567@example.test>']],
        ]];
        $this->signedOpenAi($data, false)->assertUnauthorized();
        $this->signedOpenAi($data)->assertOk();
        $this->signedOpenAi($data)->assertOk();
        $this->signedOpenAi(array_replace($data, ['id' => 'event_test_second']))->assertOk();

        foreach (DB::table('voice_events')->pluck('id') as $id) {
            app()->call([(new ProcessWebhook($id)), 'handle']);
        }

        Http::assertSentCount(1);
        $this->assertDatabaseCount('voice_calls', 1);
        $this->assertDatabaseHas('voice_calls', ['tenant' => 'platform', 'status' => 'connected', 'remote_id' => 'live_test']);
        $this->assertStringNotContainsString('+393201234567', DB::table('voice_events')->value('payload'));
    }

    public function testReceptionRoutesAndCreatesOneUrgentNotification(): void
    {
        $call = $this->inbound();
        $tools = app(ToolRegistry::class);
        $args = ['name' => 'Ada', 'number' => '+393201234567', 'summary' => 'Richiamare per l’appuntamento.', 'urgent' => true, 'confirmed' => true];
        $this->assertSame(['routed' => false], $tools->run($call, 'resolve_extension', ['code' => '999'], 'unknown'));
        $this->assertSame(['routed' => true], $tools->run($call, 'resolve_extension', ['code' => '101'], 'route'));
        $first = $tools->run($call, 'save_message', $args, 'message-1');
        $second = $tools->run($call, 'save_message', $args, 'message-2');

        $this->assertSame($first, $second);
        $this->assertDatabaseHas('voice_messages', ['id' => $first['message_id'], 'tenant' => 'application', 'owner' => 'owner']);
        $this->assertDatabaseCount('voice_messages', 1);
        $this->assertDatabaseCount('voice_notifications', 1);
    }

    public function testBriefingRequiresTheAuthenticatedOwnerAndAnExplicitAcknowledgement(): void
    {
        $message = $this->message();
        $this->actAs('owner');
        $request = VoiceAgent::requestOwnerBriefing('owner', [$message], 'brief-1');
        $this->assertSame($request, VoiceAgent::requestOwnerBriefing('owner', [$message], 'brief-1'));
        $call = app(Notifications::class)->claim($request);
        $calls = app(CallLifecycle::class);
        $calls->apply($call->id, 'submitted', ['remote_id' => 'live_outbound']);
        $calls->apply($call->id, 'connected');

        $tools = app(ToolRegistry::class);
        $this->assertSame(['error' => 'confirmation_required'], $tools->run($call->id, 'get_briefing', [], 'initial'));
        $this->actAs('other');
        $this->postJson('/voice-agent/calls/'.$call->id.'/confirm')->assertNotFound();
        $this->actAs('owner');
        $this->postJson('/voice-agent/calls/'.$call->id.'/confirm')->assertNoContent();
        $this->assertSame(['error' => 'acknowledgement_required'], $tools->run($call->id, 'acknowledge_messages', ['confirmed' => true], 'too-early'));
        $this->assertSame($message, $tools->run($call->id, 'get_briefing', [], 'authorized')['messages'][0]['id']);
        $tools->run($call->id, 'acknowledge_messages', ['confirmed' => true], 'confirmed');
        $calls->apply($call->id, 'ended');
        $this->assertSame('acknowledged', VoiceAgent::status($request)['status']);
        $this->assertNotNull(DB::table('voice_messages')->where('id', $message)->value('acknowledged_at'));
        $this->assertSame(['error' => 'inactive_call'], $tools->run($call->id, 'get_briefing', [], 'authorized'));
    }

    public function testAnAmbiguousDialNeverSubmitsAgainAndAnAnsweredCallNeedsProviderEvidence(): void
    {
        $this->actAs('owner');
        $notifications = app(Notifications::class);
        Http::fake(['api.openai.com/v1/live/sessions' => Http::response(['error' => ['code' => 'timeout']], 504)]);
        $id = VoiceAgent::requestSelfCall('receptionist', 'owner', 'self-1');

        app()->call([(new DialNotification($id)), 'handle']);
        app()->call([(new DialNotification($id)), 'handle']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['transport']['destination'] === '+393200001111'
            && $request['transport']['trunk']['caller_number'] === '+390550001111'
            && $request['session']['delegation']['type'] === 'responses');
        $this->assertSame('unknown', VoiceAgent::status($id)['calls'][0]['status']);
        $this->assertNull($notifications->claim($id));
        $this->assertDatabaseHas('voice_quota_reservations', ['released_at' => null]);
    }

    public function testCertainNoAnswerAllowsOnlyOneRetryAndDoesNotAcknowledge(): void
    {
        $this->actAs('owner');
        $id = VoiceAgent::requestOwnerBriefing('owner', [$message = $this->message()], 'brief-2');
        $notifications = app(Notifications::class);
        $calls = app(CallLifecycle::class);
        $first = $notifications->claim($id);
        $calls->apply($first->id, 'no_answer');
        $this->assertNull($notifications->claim($id));

        $this->travel(5)->minutes();
        $second = $notifications->claim($id);
        $this->assertNotSame($first->id, $second->id);
        $calls->apply($second->id, 'no_answer');
        $this->assertSame('expired', VoiceAgent::status($id)['status']);
        $this->assertNull(DB::table('voice_messages')->where('id', $message)->value('acknowledged_at'));
    }

    public function testCdrReconciliationAndPeriodSnapshotAreIdempotent(): void
    {
        $this->actAs('owner');
        $id = VoiceAgent::requestSelfCall('receptionist', 'owner', 'ledger');
        $call = app(Notifications::class)->claim($id);
        app(CallLifecycle::class)->apply($call->id, 'submitted', ['remote_id' => 'live_billed']);
        $row = [
            'Call ID' => 'sip-test', 'P-Charge-Info' => $call->token, 'Date/Time Start (UTC)' => '2026-11-27 11:00:00',
            'Date/Time Connect (UTC)' => '2026-11-27 11:00:02', 'Date/Time End (UTC)' => '2026-11-27 11:01:02',
            'Call Duration (sec)' => '60', 'Billing Duration (sec)' => '60', 'Charged (USD)' => '0.12',
        ];
        $cdr = app(DidwwCdr::class);
        $this->assertSame(1, $cdr->import([$row], 'platform-didww', 'outbound')['processed']);
        $cdr->import([$row], 'platform-didww', 'outbound');

        $ledger = app(UsageLedger::class);
        $start = Carbon::parse('2026-11-01', 'UTC');
        $end = Carbon::parse('2026-12-01', 'UTC');
        $snapshot = $ledger->close('application', $start, $end);
        $this->assertDatabaseCount('voice_usage', 2);
        $this->assertDatabaseCount('voice_charge_events', 1);
        $this->assertDatabaseHas('voice_charge_events', ['amount' => 0.3, 'kind' => 'charge']);
        $row['Billing Duration (sec)'] = '70';
        $cdr->import([$row], 'platform-didww', 'outbound');
        $this->assertDatabaseHas('voice_charge_events', ['amount' => 0.1, 'kind' => 'adjustment']);
        $this->assertSame($snapshot, $ledger->close('application', $start, $end));
        $this->assertSame('completed', VoiceAgent::status($id)['status']);
    }

    public function testElevenLabsAuthenticatesToolsAndDropsTheTranscriptFromSignedCallbacks(): void
    {
        config()->set([
            'voice-agent.voice_accounts.eleven' => [
                'driver' => 'elevenlabs', 'api_key' => 'fake-eleven', 'webhook_secret' => 'signed-eleven',
                'tool_secrets' => ['agent_owner' => 'tool-secret'],
            ],
            'voice-agent.profiles.owner_briefing.agent_ids' => ['eleven' => 'agent_owner'],
            'voice-agent.profiles.owner_briefing.voice_account' => 'eleven',
            'voice-agent.lines.055.phone_ids' => ['eleven' => 'phone_test'],
        ]);
        $this->actAs('owner');
        $id = VoiceAgent::requestOwnerBriefing('owner', [$message = $this->message()], 'eleven-brief');
        Http::fake(['api.elevenlabs.io/v1/convai/sip-trunk/outbound-call' => Http::response([
            'success' => true, 'conversation_id' => 'conv_test', 'sip_call_id' => 'sip_test',
        ])]);

        app()->call([(new DialNotification($id)), 'handle']);
        $call = VoiceAgent::status($id)['calls'][0];
        $this->assertSame('submitted', $call['status']);
        Http::assertSent(fn (Request $request) => $request['agent_phone_number_id'] === 'phone_test'
            && array_keys($request['conversation_initiation_client_data']['dynamic_variables']) === ['secret__voice_attempt']);

        $url = '/webhooks/voice-agent/elevenlabs/eleven/tools/agent_owner/get_briefing';
        $arguments = ['conversation_id' => 'conv_test', 'sip_call_id' => 'sip_test', 'arguments' => []];
        $this->postJson($url, $arguments)->assertUnauthorized();
        $this->postJson($url, $arguments, ['Authorization' => 'Bearer tool-secret'])
            ->assertOk()->assertExactJson(['error' => 'confirmation_required']);
        $this->postJson('/voice-agent/calls/'.$call['id'].'/confirm')->assertNoContent();
        $this->postJson($url, $arguments, ['Authorization' => 'Bearer tool-secret'])
            ->assertOk()->assertJsonPath('messages.0.id', $message);

        $callback = Data::json(['type' => 'post_call_transcription', 'data' => [
            'agent_id' => 'agent_owner', 'conversation_id' => 'conv_test', 'status' => 'done',
            'transcript' => [['message' => 'Private audio transcript']],
            'metadata' => ['phone_call' => ['direction' => 'outbound', 'call_sid' => 'sip_test'],
                'start_time_unix_secs' => Data::now()->timestamp, 'call_duration_secs' => 5],
        ]]);
        $timestamp = Data::now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$callback, 'signed-eleven');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ELEVENLABS_SIGNATURE' => "t=$timestamp,v0=$signature"];
        $this->call('POST', '/webhooks/voice-agent/elevenlabs/eleven', [], [], [], $headers, $callback)->assertOk();
        $this->call('POST', '/webhooks/voice-agent/elevenlabs/eleven', [], [], [], $headers, $callback)->assertOk();
        $event = DB::table('voice_events')->first();
        $this->assertStringNotContainsString('Private audio transcript', Crypt::decryptString($event->payload));
        app()->call([(new ProcessWebhook($event->id)), 'handle']);
        $this->assertDatabaseCount('voice_events', 1);
        $this->assertDatabaseCount('voice_usage', 1);
        $this->assertSame('expired', VoiceAgent::status($id)['status']);
        $this->assertNull(DB::table('voice_messages')->where('id', $message)->value('acknowledged_at'));
    }

    public function testSidebandGreetsOnceAndResumesAnAuthorizedDelegation(): void
    {
        $id = $this->inbound();
        $lease = 'test-lease';
        DB::table('voice_calls')->where('id', $id)->update(['lease_token' => $lease]);
        $call = DB::table('voice_calls')->where('id', $id)->first();
        $socket = new class implements SidebandConnection
        {
            public array $sent = [];

            public function receive(float $timeout): ?array
            {
                return null;
            }

            public function send(array $event): void
            {
                $this->sent[] = $event;
            }

            public function close(): void {}
        };
        $handler = app(OpenAiEvents::class);
        $handler->greet($socket, $call, $lease);
        $handler->greet($socket, $call, $lease);
        $function = ['type' => 'response.event', 'delegation_id' => 'delegate-1',
            'event' => ['type' => 'response.output_item.done', 'item' => [
                'type' => 'function_call', 'name' => 'resolve_extension', 'call_id' => 'tool-1',
                'arguments' => '{"code":"101"}',
            ]]];
        $handler->handle($socket, $call, $lease, $function);
        $handler->handle($socket, $call, $lease, $function);
        Queue::assertPushed(RunTool::class, 1);
        app()->call([Queue::pushed(RunTool::class)->first(), 'handle']);
        $handler->handle($socket, $call, $lease, [
            'type' => 'response.event', 'delegation_id' => 'delegate-1',
            'event' => ['type' => 'response.completed', 'response' => ['id' => 'response_test']],
        ]);
        $handler->sendReady($socket, $id, $lease);
        $handler->sendReady($socket, $id, $lease);

        $this->assertSame(['session.commentary.append', 'response.item.create', 'response.create'], array_column($socket->sent, 'type'));
        $this->assertSame(['routed' => true], Data::array($socket->sent[1]['item']['output']));
    }

    public function testSharedInboundAllocationPreservesTotalsAcrossCumulativeAndFinalUsage(): void
    {
        $id = $this->inbound();
        $usage = [
            'component' => 'voice', 'provider' => 'openai', 'source' => 'live_session', 'remote_id' => 'live_test',
            'unit' => 'seconds', 'status' => 'estimated', 'quantity' => 10,
        ];
        $ledger = app(UsageLedger::class);
        $ledger->record($id, $usage);
        $this->travel(10)->seconds();
        app(ToolRegistry::class)->run($id, 'resolve_extension', ['code' => '101'], 'routing');
        $this->travel(20)->seconds();
        app(CallLifecycle::class)->apply($id, 'ended');
        $ledger->record($id, array_replace($usage, ['status' => 'confirmed', 'quantity' => 30]));
        $ledger->record($id, $usage);

        $this->assertDatabaseCount('voice_usage', 2);
        $this->assertDatabaseHas('voice_usage', ['tenant' => 'platform', 'quantity' => 10, 'status' => 'confirmed']);
        $this->assertDatabaseHas('voice_usage', ['tenant' => 'application', 'quantity' => 20, 'status' => 'confirmed']);
    }

    public function testManagedTenantsShareTheCallerIdAndKeepTheirOwnProfilesAndCalls(): void
    {
        config()->set([
            'voice-agent.tenants.application.profiles.receptionist' => ['version' => '1-a', 'instructions' => 'Tenant A'],
            'voice-agent.tenants.second.profiles.receptionist' => ['version' => '1-b', 'instructions' => 'Tenant B'],
            'voice-agent.recipients.second.owner' => [
                'number' => '+393200001112', 'purposes' => ['self'], 'verified' => true,
            ],
        ]);

        $this->actAs('owner');
        $first = VoiceAgent::requestSelfCall('receptionist', 'owner', 'shared-key');
        config()->set('voice-agent.single_tenant', 'second');
        $second = VoiceAgent::requestSelfCall('receptionist', 'owner', 'shared-key');
        $this->assertNotSame($first, $second);
        $this->assertNull(VoiceAgent::status($first));

        Http::fake(['api.openai.com/v1/live/sessions' => Http::sequence()
            ->push(['session' => ['id' => 'live_tenant_a']])->push(['session' => ['id' => 'live_tenant_b']])]);
        app()->call([(new DialNotification($first)), 'handle']);
        app()->call([(new DialNotification($second)), 'handle']);
        $sent = Http::recorded()->map(fn (array $pair) => [
            $pair[0]['transport']['trunk']['caller_number'], $pair[0]['session']['instructions'],
        ])->all();

        $this->assertSame([['+390550001111', 'Tenant A'], ['+390550001111', 'Tenant B']], $sent);
        $this->assertSame('submitted', VoiceAgent::status($second)['calls'][0]['status']);
    }

    public function testByokUsageRetainsTheVendorCostWithoutChargingTheTenant(): void
    {
        config()->set([
            'voice-agent.voice_accounts.private' => [
                'tenant' => 'application', 'driver' => 'openai_live', 'project_id' => 'proj_private',
            ],
            'voice-agent.tenants.application.voice_account' => 'private',
            'voice-agent.tenants.application.tariff.rates.voice.seconds' => '0.01',
        ]);
        $this->actAs('owner');
        $request = VoiceAgent::requestSelfCall('receptionist', 'owner', 'byok');
        $call = app(Notifications::class)->claim($request);
        $this->assertSame('private', $call->account);
        app(UsageLedger::class)->record($call->id, [
            'component' => 'voice', 'provider' => 'openai', 'source' => 'live_session',
            'remote_id' => 'live_byok', 'status' => 'confirmed', 'quantity' => '10',
            'unit' => 'seconds', 'cost' => '0.01', 'currency' => 'USD',
        ]);

        $this->assertDatabaseHas('voice_usage', ['account' => 'private', 'vendor_cost' => 0.01, 'customer_price' => null]);
        $this->assertDatabaseCount('voice_charge_events', 0);
    }

    public function testTwoMySqlWorkersCannotClaimTheSameTenantQuota(): void
    {
        if (!getenv('VOICE_AGENT_TEST_DB') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('This test uses two independent MySQL worker processes.');
        }
        config()->set('voice-agent.recipients.application.another', [
            'number' => '+393200002222', 'purposes' => ['self'], 'verified' => true,
        ]);
        $notifications = app(Notifications::class);
        $requests = [
            $notifications->schedule('application', 'self', 'owner', 'receptionist', [], 'concurrent-1'),
            $notifications->schedule('application', 'self', 'another', 'receptionist', [], 'concurrent-2'),
        ];
        DB::disconnect();
        $workers = [];
        foreach ($requests as $id) {
            $worker = pcntl_fork();
            if ($worker === 0) {
                try {
                    DB::purge();
                    $notifications->claim($id);
                    exit(0);
                } catch (\Throwable $failure) {
                    fwrite(STDERR, $failure->getMessage().PHP_EOL);
                    exit(1);
                }
            }
            $this->assertGreaterThan(0, $worker);
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            pcntl_waitpid($worker, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge();

        $this->assertDatabaseCount('voice_calls', 1);
        $this->assertDatabaseCount('voice_quota_reservations', 1);
    }

    public function testRedisLeaseFencesACompetingOwner(): void
    {
        if (!getenv('VOICE_AGENT_TEST_REDIS')) {
            $this->markTestSkipped('Set VOICE_AGENT_TEST_REDIS=1 to run against local Redis.');
        }

        $lease = app(SessionLease::class);
        $id = Data::id();
        try {
            $this->assertTrue($lease->acquire($id, 'first'));
            $this->assertFalse($lease->acquire($id, 'second'));
            $this->assertFalse($lease->renew($id, 'second'));
            $lease->release($id, 'second');
            $this->assertTrue($lease->renew($id, 'first'));
            $lease->release($id, 'first');
            $this->assertTrue($lease->acquire($id, 'second'));
        } finally {
            $lease->release($id, 'first');
            $lease->release($id, 'second');
        }
    }

    private function signedOpenAi(array $body, bool $valid = true): \Illuminate\Testing\TestResponse
    {
        $content = Data::json($body);
        $id = 'webhook-'.$body['id'];
        $timestamp = Data::now()->timestamp;
        $signature = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$content, 'signature-test', true));

        return $this->call('POST', '/webhooks/voice-agent/openai', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => $valid ? 'v1,'.$signature : 'v1,invalid',
        ], $content);
    }

    private function actAs(string $id): void
    {
        $this->actingAs(new GenericUser(['id' => $id]));
    }

    private function inbound(): string
    {
        $call = app(\Bramato\VoiceAgent\Support\IncomingCalls::class)
            ->inbound('openai_live', 'platform-openai', ['remote_id' => 'live_'.Data::id()]);
        app(CallLifecycle::class)->apply($call->id, 'connected');

        return $call->id;
    }

    private function message(): string
    {
        $id = Data::id();
        DB::table('voice_messages')->insert([
            'id' => $id, 'call_id' => $this->inbound(), 'tenant' => 'application', 'owner' => 'owner',
            'content' => Crypt::encryptString(Data::json(['summary' => 'Messaggio di prova'])),
            'urgent' => false, 'created_at' => Data::now(), 'updated_at' => Data::now(),
        ]);

        return $id;
    }
}
