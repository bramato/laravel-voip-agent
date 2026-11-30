<?php

namespace Bramato\VoiceAgent\Drivers;

use Bramato\VoiceAgent\Contracts\SipRouteResolver;
use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Contracts\VoiceDriver;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\ToolRegistry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class OpenAiLive implements VoiceDriver
{
    private const BASE = 'https://api.openai.com/v1/live/sessions';

    public function __construct(
        private readonly VoiceConfigurationResolver $accounts,
        private readonly ToolRegistry $tools,
    ) {}

    public function capabilities(): array
    {
        return ['inbound_accept', 'sideband', 'hangup', 'cumulative_usage'];
    }

    public function dial(object $call, string $correlation): DialResult
    {
        $snapshot = Data::array($call->configuration);
        $carrier = $this->accounts->account('carrier', $snapshot['carrier_account']);
        if (isset($carrier['route_resolver'])) {
            $resolver = app($carrier['route_resolver']);
            if (!$resolver instanceof SipRouteResolver) {
                return new DialResult('failed', reason: 'invalid_sip_resolver');
            }
            $carrier = $resolver->route($snapshot['carrier_account'], $call->id, $correlation);
        }
        if (empty($carrier['sip_url']) || empty($carrier['sip_username']) || empty($carrier['sip_password'])) {
            return new DialResult('failed', reason: 'missing_sip_credentials');
        }

        $http = $this->http($call->account, $snapshot['project_id']);
        if (!$http || empty($snapshot['model']) || empty($snapshot['delegation_model'])) {
            return new DialResult('failed', reason: 'missing_voice_configuration');
        }

        try {
            $response = $http->post(self::BASE, [
                'session' => $this->session($snapshot),
                'transport' => [
                    'type' => 'sip',
                    'destination' => Crypt::decryptString($call->destination),
                    'trunk' => [
                        'provider_url' => $carrier['sip_url'],
                        'auth' => [
                            'type' => 'digest',
                            'username' => $carrier['sip_username'],
                            'password' => $carrier['sip_password'],
                        ],
                        'caller_number' => $snapshot['caller_id'],
                    ],
                ],
            ]);
        } catch (ConnectionException) {
            return new DialResult('unknown', reason: 'submission_ambiguous');
        }

        $id = Data::identifier($response->json('session.id'));
        if ($response->successful() && $id !== null) {
            return new DialResult('submitted', $id);
        }

        return in_array($response->status(), [400, 401, 403, 404, 422, 429], true)
            ? new DialResult('failed', reason: 'submission_rejected')
            : new DialResult('unknown', reason: 'submission_ambiguous');
    }

    public function accept(object $call, int $timeout): string
    {
        $snapshot = Data::array($call->configuration);
        $http = $this->http($call->account, $snapshot['project_id']);
        if (!$http || empty($snapshot['model']) || empty($snapshot['delegation_model'])) {
            return 'failed';
        }

        try {
            $response = $http->timeout($timeout)->connectTimeout(min(2, $timeout))
                ->post($this->action($call->remote_id, 'accept'), ['session' => $this->session($snapshot)]);
        } catch (ConnectionException) {
            return 'unknown';
        }

        if ($response->successful()) {
            return 'connected';
        }

        return $response->json('error.code') === 'decision_already_made' || $response->serverError()
            ? 'unknown'
            : 'rejected';
    }

    public function reject(string $account, string $remoteId): void
    {
        try {
            $this->http($account)?->post($this->action($remoteId, 'reject'), ['status_code' => 486]);
        } catch (ConnectionException) {
            // An unconfirmed SIP decision expires at the carrier.
        }
    }

    public function hangup(object $call): void
    {
        $snapshot = Data::array($call->configuration);
        try {
            $this->http($call->account, $snapshot['project_id'])?->send('POST', $this->action($call->remote_id, 'hangup'));
        } catch (ConnectionException) {
            // A successful request still needs session.closed or carrier evidence.
        }
    }

    public function attachment(object $call): ?array
    {
        $config = Data::array($call->configuration);
        $headers = $this->headers($call->account, $config['project_id']);

        return $headers === null ? null : [
            'wss://api.openai.com/v1/live/sessions/'.rawurlencode($call->remote_id).'/attach',
            $headers,
        ];
    }

    public function observe(object $call): ?array
    {
        // SIP status comes from sideband events or positively correlated carrier records.
        return null;
    }

    private function session(array $config): array
    {
        $instructions = $config['instructions'];
        if (!empty($config['first_message']) && !empty($config['language'])) {
            $instructions = 'Use the configured conversation language ('.$config['language'].").\n\n".$instructions;
        }

        return [
            'type' => 'live',
            'model' => $config['model'],
            'instructions' => $instructions,
            'store' => false,
            'audio' => ['output' => ['voice' => $config['voice'] ?? 'marin']],
            'delegation' => [
                'type' => 'responses',
                'responses' => [
                    'model' => $config['delegation_model'],
                    'instructions' => 'Run only the tools necessary for the request. Report only the verified outcome returned by Laravel.',
                    'parallel_tool_calls' => false,
                    'tools' => $this->tools->providerSchemas($config['tools']),
                ],
            ],
        ];
    }

    private function headers(string $id, ?string $project = null): ?array
    {
        $account = $this->accounts->account('voice', $id);
        if (($account['driver'] ?? null) !== 'openai_live' || empty($account['api_key'])
            || ($project !== null && $project !== ($account['project_id'] ?? null))) {
            return null;
        }

        return array_filter([
            'Authorization' => 'Bearer '.$account['api_key'],
            'OpenAI-Project' => $project ?? $account['project_id'] ?? null,
        ]);
    }

    private function http(string $id, ?string $project = null): ?PendingRequest
    {
        $headers = $this->headers($id, $project);

        return $headers === null ? null : Http::acceptJson()->asJson()->withoutRedirecting()->withHeaders($headers)
            ->connectTimeout(2)->timeout(config('voice-agent.dial_timeout_seconds'));
    }

    private function action(string $remoteId, string $action): string
    {
        return self::BASE.'/'.rawurlencode($remoteId).'/'.$action;
    }
}
