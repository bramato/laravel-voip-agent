<?php

namespace Bramato\VoiceAgent\Drivers;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Contracts\VoiceDriver;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class ElevenLabs implements VoiceDriver
{
    private const BASE = 'https://api.elevenlabs.io/v1/convai';

    public function __construct(private readonly VoiceConfigurationResolver $accounts) {}

    public function capabilities(): array
    {
        return ['webhook_tools', 'post_call', 'conversation_lookup'];
    }

    public function dial(object $call, string $correlation): DialResult
    {
        $snapshot = Data::array($call->configuration);
        $http = $this->http($call->account);
        if (!$http || empty($snapshot['agent_id']) || empty($snapshot['phone_id'])) {
            return new DialResult('failed', reason: 'missing_voice_configuration');
        }

        try {
            $response = $http->post(self::BASE.'/sip-trunk/outbound-call', [
                'agent_id' => $snapshot['agent_id'],
                'agent_phone_number_id' => $snapshot['phone_id'],
                'to_number' => Crypt::decryptString($call->destination),
                'conversation_initiation_client_data' => [
                    'dynamic_variables' => ['secret__voice_attempt' => $correlation],
                ],
            ]);
        } catch (ConnectionException) {
            return new DialResult('unknown', reason: 'submission_ambiguous');
        }

        if ($response->successful() && $response->json('success') === true) {
            return new DialResult(
                'submitted',
                Data::identifier($response->json('conversation_id')),
                Data::identifier($response->json('sip_call_id')),
            );
        }

        return in_array($response->status(), [400, 401, 403, 404, 422, 429], true)
            ? new DialResult('failed', reason: 'submission_rejected')
            : new DialResult('unknown', reason: 'submission_ambiguous');
    }

    public function observe(object $call): ?array
    {
        $http = $this->http($call->account);
        if (!$http || $call->remote_id === null) {
            return null;
        }

        try {
            $response = $http->get(self::BASE.'/conversations/'.rawurlencode($call->remote_id));
        } catch (ConnectionException) {
            return null;
        }

        if (!$response->successful()) {
            return null;
        }

        $data = $response->json();
        $snapshot = Data::array($call->configuration);
        if (($data['agent_id'] ?? null) !== $snapshot['agent_id'] || ($data['conversation_id'] ?? null) !== $call->remote_id) {
            return null;
        }

        return self::metadata($data, 'post_call_transcription');
    }

    /** Extract call evidence only. A snapshot of the provider transcript is never retained. */
    public static function metadata(array $data, string $type): array
    {
        $metadata = $data['metadata'] ?? [];
        $phone = $metadata['phone_call'] ?? [];
        $failure = $metadata['body'] ?? [];
        $params = $data['conversation_initiation_client_data']['dynamic_variables'] ?? [];
        $start = $metadata['start_time_unix_secs'] ?? null;
        $seconds = $metadata['call_duration_secs'] ?? null;
        $isTelephone = is_array($phone) && $phone !== [];
        $status = match (true) {
            $type === 'call_initiation_failure' => match ((int) ($failure['sip_status_code'] ?? 0)) {
                486, 600 => 'busy',
                408, 480 => 'no_answer',
                603 => 'rejected',
                default => 'failed',
            },
            ($data['status'] ?? null) === 'done' && $isTelephone => 'ended',
            default => null,
        };

        return [
            'remote_id' => Data::identifier($data['conversation_id'] ?? null),
            'agent' => Data::identifier($data['agent_id'] ?? null),
            'sip_id' => Data::identifier($phone['call_sid'] ?? $phone['sip_call_id'] ?? $failure['sip_call_id'] ?? $params['system__call_id'] ?? null),
            'direction' => match ($phone['direction'] ?? null) {
                'inbound' => 'inbound',
                'outbound' => 'outbound',
                default => null,
            },
            'token' => Data::attemptToken(is_string($params['secret__voice_attempt'] ?? null) ? $params['secret__voice_attempt'] : null),
            'state' => $status,
            'connected_at' => $isTelephone && is_int($start) && is_int($seconds) && $seconds > 0
                ? Data::now()->setTimestamp($start)->toDateTimeString()
                : null,
            'ended_at' => $status === 'ended' && is_int($start) && is_int($seconds) && $seconds >= 0
                ? Data::now()->setTimestamp($start + $seconds)->toDateTimeString()
                : null,
            'seconds' => is_int($seconds) && $seconds >= 0 ? $seconds : null,
            'cost' => isset($metadata['currency']) && is_numeric($metadata['cost_fiat'] ?? null) ? $metadata['cost_fiat'] : null,
            'currency' => is_string($metadata['currency'] ?? null) ? strtoupper($metadata['currency']) : null,
            'credits' => isset($metadata['cost']) && is_int($metadata['cost']) && $metadata['cost'] >= 0 ? $metadata['cost'] : null,
        ];
    }

    private function http(string $accountId): ?PendingRequest
    {
        $account = $this->accounts->account('voice', $accountId);
        if (($account['driver'] ?? null) !== 'elevenlabs' || empty($account['api_key'])) {
            return null;
        }

        return Http::acceptJson()->asJson()->withoutRedirecting()->withHeaders(['xi-api-key' => $account['api_key']])
            ->connectTimeout(2)->timeout(config('voice-agent.dial_timeout_seconds'));
    }
}
