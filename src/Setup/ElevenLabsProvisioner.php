<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\ToolRegistry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final readonly class ElevenLabsProvisioner
{
    private const API = 'https://api.elevenlabs.io/v1';

    public function __construct(private ToolRegistry $tools) {}

    /** @return array{issue?: string, agent_id?: string} */
    public function run(Installation $setup, array $values): array
    {
        $step = $setup->row->step;
        $role = str_starts_with($step, 'create_') ? substr($step, 7) : null;

        try {
            return match (true) {
                $step === 'verify_elevenlabs' => $this->verify($setup),
                $step === 'connect_line' => $this->connectLine($setup),
                isset($values['agent_id']) => $this->recover($setup, $role, $values['agent_id']),
                default => $this->create($setup, $role),
            };
        } catch (ConnectionException) {
            return ['issue' => $role !== null ? 'remote_result_unknown' : 'provider_unavailable'];
        }
    }

    private function verify(Installation $setup): array
    {
        $phone = $this->http($setup)->get($this->phoneUrl($setup));
        if (!$phone->successful()) {
            return ['issue' => $this->failure($phone)];
        }
        if ($phone->json('provider') !== 'sip_trunk' || $phone->json('phone_number') !== $setup->data['line']['did']) {
            return ['issue' => 'phone_mismatch'];
        }
        if (($setup->inbound() && !is_array($phone->json('inbound_trunk')))
            || ($setup->outbound() && !is_array($phone->json('outbound_trunk')) && !is_array($phone->json('provider_config')))) {
            return ['issue' => 'trunk_missing'];
        }
        if ($setup->inbound() && $phone->json('assigned_agent') !== null) {
            return ['issue' => 'phone_already_assigned'];
        }

        $response = $this->http($setup)->get(self::API.'/workspace/webhooks');
        if (!$response->successful()) {
            return ['issue' => $this->failure($response)];
        }
        $webhooks = $response->json('webhooks', []);
        foreach (is_array($webhooks) ? $webhooks : [] as $webhook) {
            if (($webhook['webhook_id'] ?? null) === $setup->data['provider']['webhook_id']
                && ($webhook['webhook_url'] ?? null) === $setup->callback()
                && ($webhook['auth_type'] ?? null) === 'hmac'
                && !($webhook['is_disabled'] ?? true) && !($webhook['is_auto_disabled'] ?? true)) {
                return [];
            }
        }

        return ['issue' => 'webhook_mismatch'];
    }

    private function create(Installation $setup, string $role): array
    {
        $profile = $setup->profile($role);
        $prompt = [
            'prompt' => $profile['instructions'],
            'llm' => $profile['conversation_model'],
            'enable_parallel_tool_calls' => false,
            'tools' => $this->webhookTools($setup, $role, $profile['tools']),
        ];
        $agent = ['language' => $profile['language'], 'first_message' => $profile['first_message'], 'prompt' => $prompt];
        if ($role === 'owner_briefing') {
            $agent['dynamic_variables'] = ['dynamic_variable_placeholders' => (object) ['secret__voice_attempt' => '']];
        }

        $response = $this->http($setup)->post(self::API.'/convai/agents/create', [
            'name' => $setup->agentName($role),
            'conversation_config' => [
                'agent' => $agent,
                'tts' => ['voice_id' => $profile['voice'], 'model_id' => $profile['tts_model']],
                'conversation' => ['max_duration_seconds' => $profile['max_duration_seconds']],
            ],
            'platform_settings' => [
                'privacy' => ['record_voice' => false, 'delete_transcript_and_pii' => true],
                'workspace_overrides' => ['webhooks' => [
                    'post_call_webhook_id' => $setup->data['provider']['webhook_id'],
                    'events' => ['transcript', 'call_initiation_failure'],
                    'exclude_transcript' => true,
                ]],
            ],
        ]);
        $agentId = Data::identifier($response->json('agent_id'), 128);
        if ($response->successful() && $agentId !== null) {
            return ['agent_id' => $agentId];
        }
        if ($response->successful() || !in_array($response->status(), [400, 401, 403, 404, 422, 429], true)) {
            return ['issue' => 'remote_result_unknown'];
        }

        return ['issue' => $this->failure($response)];
    }

    private function recover(Installation $setup, string $role, string $agentId): array
    {
        $response = $this->http($setup)->get(self::API.'/convai/agents/'.rawurlencode($agentId));
        if (!$response->successful() || $response->json('name') !== $setup->agentName($role)
            || $response->json('agent_id') !== $agentId) {
            return ['issue' => 'remote_result_unknown'];
        }

        return ['agent_id' => $agentId];
    }

    private function connectLine(Installation $setup): array
    {
        $url = $this->phoneUrl($setup);
        $response = $this->http($setup)->get($url);
        if (!$response->successful()) {
            return ['issue' => $this->failure($response)];
        }
        if ($response->json('provider') !== 'sip_trunk' || $response->json('phone_number') !== $setup->data['line']['did']) {
            return ['issue' => 'phone_mismatch'];
        }

        $agent = $setup->data['agents']['receptionist'];
        $assigned = $response->json('assigned_agent');
        if ($assigned !== null) {
            return ($assigned['agent_id'] ?? null) === $agent ? [] : ['issue' => 'phone_already_assigned'];
        }

        $response = $this->http($setup)->patch($url, ['agent_id' => $agent]);

        return $response->successful() && $response->json('assigned_agent.agent_id') === $agent
            ? []
            : ['issue' => $response->successful() ? 'provider_unavailable' : $this->failure($response)];
    }

    private function webhookTools(Installation $setup, string $role, array $allowed): array
    {
        $tools = [];
        foreach ($this->tools->providerSchemas($allowed) as $tool) {
            $arguments = [];
            foreach ((array) $tool['parameters']['properties'] as $name => $type) {
                $arguments[$name] = $type + ['description' => $this->argumentDescription($name)];
            }
            $properties = [
                'conversation_id' => ['type' => 'string', 'dynamic_variable' => 'system__conversation_id'],
                'sip_call_id' => ['type' => 'string', 'dynamic_variable' => 'system__call_id'],
            ];
            $required = array_keys($properties);
            $headers = ['Authorization' => 'Bearer '.$setup->data['tool_tokens'][$role]];
            if ($role === 'receptionist') {
                $properties['called'] = ['type' => 'string', 'dynamic_variable' => 'system__called_number'];
                $properties['caller'] = ['type' => 'string', 'dynamic_variable' => 'system__caller_id'];
                $required[] = 'called';
            } else {
                $headers['X-Voice-Attempt'] = ['variable_name' => 'secret__voice_attempt'];
            }
            if ($arguments !== []) {
                $properties['arguments'] = [
                    'type' => 'object', 'properties' => $arguments, 'required' => array_keys($arguments),
                ];
                $required[] = 'arguments';
            }

            $tools[] = [
                'type' => 'webhook',
                'name' => $tool['name'],
                'description' => $tool['description'],
                'api_schema' => [
                    'url' => $setup->callback().'/tools/'.$role.'/'.$tool['name'],
                    'method' => 'POST',
                    'request_headers' => $headers,
                    'request_body_schema' => ['type' => 'object', 'properties' => $properties, 'required' => $required],
                ],
            ];
        }

        return $tools;
    }

    private function argumentDescription(string $name): string
    {
        return match ($name) {
            'name' => 'Caller’s name as confirmed by the caller.',
            'number' => 'Caller-confirmed callback number in international format.',
            'summary' => 'Concise, factual reason for the call.',
            'urgent' => 'True only when the caller says the matter is urgent.',
            'confirmed' => 'True only after an explicit spoken confirmation.',
            'topic' => 'Topic for the public office-information lookup.',
        };
    }

    private function phoneUrl(Installation $setup): string
    {
        return self::API.'/convai/phone-numbers/'.rawurlencode($setup->data['provider']['phone_id']);
    }

    private function http(Installation $setup): PendingRequest
    {
        return Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(2)->timeout(6)
            ->withHeaders(['xi-api-key' => $setup->data['provider']['api_key']]);
    }

    private function failure(Response $response): string
    {
        return match ($response->status()) {
            401, 403 => 'provider_permission_denied',
            404 => 'provider_resource_missing',
            400, 422 => 'provider_rejected',
            default => 'provider_unavailable',
        };
    }
}
