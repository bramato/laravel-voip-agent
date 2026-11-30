<?php

namespace Bramato\VoiceAgent\Drivers;

use Bramato\VoiceAgent\Contracts\SidebandConnection;
use Bramato\VoiceAgent\Jobs\RunTool;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\UsageLedger;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class OpenAiEvents
{
    private array $responses = [];

    public function __construct(
        private readonly CallLifecycle $calls,
        private readonly UsageLedger $ledger,
    ) {}

    public function handle(SidebandConnection $socket, object $call, string $lease, array $event): void
    {
        if (isset($event['session_id']) && $event['session_id'] !== $call->remote_id) {
            return;
        }
        $type = $event['type'] ?? '';
        $evidence = ['sip_id' => Data::identifier($event['transport']['sip_call_id'] ?? $event['sip_call_id'] ?? null)];
        switch ($type) {
            case 'transport.answered':
                $this->calls->apply($call->id, 'connected', $evidence, $lease);
                $this->greet($socket, $call, $lease);
                break;
            case 'transport.failed':
                $code = $event['error']['code'] ?? '';
                $failure = match ($code) {
                    'busy', 'sip_busy', 'sip_486', 'sip_600' => 'busy',
                    'no_answer', 'sip_no_answer', 'sip_408', 'sip_480' => 'no_answer',
                    'rejected', 'sip_603' => 'rejected',
                    default => 'failed',
                };
                $this->calls->apply($call->id, $failure, $evidence + ['reason' => 'provider_transport_failed'], $lease);
                break;
            case 'session.closed':
                $this->calls->apply($call->id, 'ended', $evidence + ['reason' => 'provider_session_closed'], $lease);
                $this->usage($call, $event, true);
                break;
            case 'session.usage.updated':
                $this->usage($call, $event, false);
                break;
            case 'response.event':
                $this->response($call, $lease, $event);
                break;
        }
    }

    public function greet(SidebandConnection $socket, object $call, string $lease): void
    {
        $sent = DB::table('voice_calls')->where([
            'id' => $call->id, 'status' => 'connected', 'lease_token' => $lease,
        ])->whereNull('greeting_requested_at')->update(['greeting_requested_at' => Data::now()]);
        if (!$sent) {
            return;
        }

        $text = Data::array($call->configuration)['first_message'] ?? ($call->direction === 'inbound'
            ? 'Buongiorno, sono l’assistente virtuale. Come posso aiutarla?'
            : 'Buongiorno, sono l’assistente virtuale. La contatto per un aggiornamento.');
        $socket->send([
            'type' => 'session.commentary.append', 'event_id' => 'greeting_'.$call->id,
            'delegation_id' => null, 'content' => $text,
        ]);
    }

    public function sendReady(SidebandConnection $socket, string $callId, string $lease): void
    {
        foreach ($this->responses as $id => $response) {
            if (!($response['completed'] ?? false) || empty($response['jobs'])) {
                continue;
            }
            $outputs = [];
            foreach ($response['jobs'] as $invocation => $job) {
                $cache = Cache::store(config('voice-agent.cache_store'))->get($job->key());
                if ($cache === null && microtime(true) < $response['deadline']) {
                    continue 2;
                }
                $outputs[$invocation] = $cache === null
                    ? ['error' => 'tool_timeout']
                    : Data::array(Crypt::decryptString($cache));
            }

            $active = DB::table('voice_calls')->where(['id' => $callId, 'lease_token' => $lease])
                ->whereIn('status', ['submitted', 'connected'])->exists();
            if (!$active) {
                unset($this->responses[$id]);

                continue;
            }

            foreach ($outputs as $invocation => $output) {
                $socket->send([
                    'type' => 'response.item.create',
                    'event_id' => 'tool_'.Data::key($callId, $invocation),
                    'item' => [
                        'type' => 'function_call_output', 'call_id' => $invocation, 'output' => Data::json($output),
                    ],
                ]);
            }
            $socket->send(['type' => 'response.create', 'event_id' => 'continue_'.Data::key($callId, $id)]);
            unset($this->responses[$id]);
        }
    }

    private function response(object $call, string $lease, array $envelope): void
    {
        $data = $envelope['event'] ?? [];
        $delegation = Data::identifier($envelope['delegation_id'] ?? null);
        if (!is_array($data) || $delegation === null) {
            return;
        }

        $type = $data['type'] ?? '';
        if ($type === 'response.output_item.done' && ($data['item']['type'] ?? null) === 'function_call') {
            $item = $data['item'];
            $invocation = Data::identifier($item['call_id'] ?? null);
            $tool = Data::identifier($item['name'] ?? null, 64);
            $args = is_string($item['arguments'] ?? null) ? json_decode($item['arguments'], true) : null;
            if ($invocation === null || $tool === null || isset($this->responses[$delegation]['jobs'][$invocation])) {
                return;
            }
            $job = (new RunTool($call->id, $tool, is_array($args) ? $args : [], $invocation, $lease))
                ->onConnection(config('voice-agent.queue_connection'))->onQueue(config('voice-agent.queue'));
            Bus::dispatch($job);
            $this->responses[$delegation]['jobs'][$invocation] = $job;
        }
        if ($type === 'response.completed') {
            if (isset($this->responses[$delegation]['jobs'])) {
                $this->responses[$delegation]['completed'] = true;
                $this->responses[$delegation]['deadline'] = microtime(true) + 9;
            }
            $this->delegatedUsage($call, $data['response'] ?? []);
        }
        if (in_array($type, ['response.failed', 'response.incomplete', 'response.cancelled'], true)) {
            unset($this->responses[$delegation]);
        }
    }

    private function usage(object $call, array $event, bool $final): void
    {
        $seconds = $event['usage']['seconds'] ?? null;
        if ($seconds === null && !$final) {
            return;
        }
        $this->ledger->record($call->id, [
            'component' => 'voice', 'provider' => 'openai', 'source' => 'live_session',
            'remote_id' => $call->remote_id, 'status' => $seconds === null ? 'unavailable' : ($final ? 'confirmed' : 'estimated'),
            'quantity' => $seconds, 'unit' => 'seconds',
        ]);
    }

    private function delegatedUsage(object $call, array $response): void
    {
        $id = Data::identifier($response['id'] ?? null);
        if (!$id) {
            return;
        }

        foreach (['input_tokens', 'output_tokens'] as $unit) {
            if (!isset($response['usage'][$unit])) {
                continue;
            }
            $this->ledger->record($call->id, [
                'component' => 'llm', 'provider' => 'openai', 'source' => 'live_responses',
                'remote_id' => $id, 'status' => 'confirmed', 'account' => $call->account,
                'quantity' => $response['usage'][$unit], 'unit' => $unit, 'attribute_at_observation' => true,
            ]);
        }
    }
}
