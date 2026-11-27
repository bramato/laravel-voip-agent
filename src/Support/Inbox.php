<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Drivers\ElevenLabs;
use Bramato\VoiceAgent\Jobs\ProcessWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class Inbox
{
    public function __construct(private readonly VoiceConfigurationResolver $accounts) {}

    public function openAi(Request $request, ?string $account = null): Response
    {
        return $this->receive($request, 'openai_live', $account ?? config('voice-agent.default_voice_account'));
    }

    public function elevenLabs(Request $request, string $account): Response
    {
        return $this->receive($request, 'elevenlabs', $account);
    }

    public function dispatch(string $id, string $driver): void
    {
        $queue = config($driver === 'openai_live' ? 'voice-agent.inbound_queue' : 'voice-agent.queue');
        ProcessWebhook::dispatch($id)->onConnection(config('voice-agent.queue_connection'))->onQueue($queue)->afterCommit();
    }

    private function receive(Request $request, string $driver, string $accountId): Response
    {
        abort_if(strlen($request->getContent()) > 8 * 1024 * 1024, 413);
        $account = $this->accounts->account('voice', $accountId);
        abort_unless(($account['driver'] ?? null) === $driver && WebhookSignature::valid($driver, $request, $account), 401);

        $event = json_decode($request->getContent(), true);
        abort_unless(is_array($event) && is_string($event['type'] ?? null), 400);
        $type = $event['type'];
        $data = $event['data'] ?? null;
        $openAi = $driver === 'openai_live';
        $accepted = $openAi
            ? ['live.transport.incoming', 'live.call.incoming']
            : ['post_call_transcription', 'call_initiation_failure'];
        if (!in_array($type, $accepted, true)) {
            return response('', 200);
        }
        abort_unless(is_array($data), 400);

        if ($openAi) {
            if ($type === 'live.transport.incoming' && ($data['type'] ?? null) !== 'sip') {
                return response('', 200);
            }
            $payload = $this->openAiMetadata($data, $account);
            $payload['created_at'] = is_int($event['created_at'] ?? null) ? $event['created_at'] : null;
            abort_unless($payload['remote_id'], 400);
            $remoteKey = Data::identifier($event['id'] ?? null) ?? $request->header('webhook-id');
        } else {
            $payload = ElevenLabs::metadata($data, $type);
            if ($payload['remote_id'] === null && $payload['sip_id'] === null && $payload['token'] === null) {
                return response('', 200);
            }
            $remoteKey = Data::key($type, $payload['remote_id'] ?? $payload['sip_id'] ?? $payload['token']);
        }

        $id = Data::id();
        $key = Data::key($driver, $accountId, $remoteKey);
        $inserted = DB::table('voice_events')->insertOrIgnore([
            'id' => $id,
            'dedupe_key' => $key,
            'driver' => $driver,
            'account' => $accountId,
            'type' => $type,
            'payload' => Crypt::encryptString(Data::json($payload)),
            'received_at' => Data::now(),
        ]);
        if ($inserted) {
            $this->dispatch($id, $driver);
        }

        return response('', 200);
    }

    private function openAiMetadata(array $data, array $account): array
    {
        $headers = [];
        foreach (($data['sip_headers'] ?? []) as $header) {
            if (is_string($header['name'] ?? null) && is_string($header['value'] ?? null)) {
                $headers[strtolower($header['name'])] ??= $header['value'];
            }
        }
        preg_match('/sips?:(\+[0-9]{7,15})@/i', $headers['from'] ?? '', $caller);
        $trustedHeader = $account['ingress_identity_header'] ?? '';

        return [
            'remote_id' => Data::identifier($data['session_id'] ?? null),
            'sip_id' => Data::identifier($headers['call-id'] ?? $headers['i'] ?? null),
            'identity' => $trustedHeader === '' ? null : Data::identifier($headers[strtolower($trustedHeader)] ?? null),
            'caller' => Data::phone($caller[1] ?? null),
        ];
    }
}
