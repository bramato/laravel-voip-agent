<?php

namespace Bramato\VoiceAgent\Setup;

final readonly class Installation
{
    public function __construct(
        public object $row,
        public array $data,
    ) {}

    public function alias(string $kind): string
    {
        return 'setup-'.strtolower($this->row->id).'-'.$kind;
    }

    public function provider(): string
    {
        return $this->data['purpose']['provider'] ?? '';
    }

    public function inbound(): bool
    {
        return in_array($this->data['purpose']['direction'] ?? null, ['inbound', 'both'], true);
    }

    public function outbound(): bool
    {
        return in_array($this->data['purpose']['direction'] ?? null, ['outbound', 'both'], true);
    }

    public function roles(): array
    {
        return [...($this->inbound() ? ['receptionist'] : []), ...($this->outbound() ? ['owner_briefing'] : [])];
    }

    public function callback(): ?string
    {
        $base = $this->data['public_url'] ?? $this->publicUrl();
        if ($base === null || (!$this->inbound() && $this->provider() !== 'elevenlabs')) {
            return null;
        }
        $provider = $this->provider() === 'elevenlabs' ? 'elevenlabs' : 'openai';

        return $base.'/webhooks/voice-agent/'.$provider.'/'.$this->alias('voice');
    }

    public function publicUrl(): ?string
    {
        $base = config('voice-agent.setup.public_url') ?: config('app.url');
        $parts = is_string($base) ? parse_url($base) : false;

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            ? rtrim($base, '/')
            : null;
    }

    public function profile(string $role): ?array
    {
        if (!in_array($role, $this->roles(), true) || !isset($this->data[$role])) {
            return null;
        }
        $profile = $this->data[$role];
        $tools = $role === 'receptionist' ? ['lookup_office_info', 'save_message'] : ['get_briefing', 'acknowledge_messages'];

        return [
            'name' => $profile['name'],
            'version' => $this->row->id.'-'.$this->row->revision,
            'voice_account' => $this->alias('voice'),
            'line' => $this->alias('line'),
            'language' => $profile['language'],
            'instructions' => $profile['instructions'],
            'first_message' => $profile['first_message'],
            'voice' => $profile['voice'],
            'max_duration_seconds' => $profile['max_duration_seconds'],
            'tools' => $tools,
            'agent_id' => $this->data['agents'][$role] ?? null,
            'conversation_model' => $profile['conversation_model'] ?? null,
            'tts_model' => $profile['tts_model'] ?? null,
        ];
    }

    public function voiceAccount(): array
    {
        $account = $this->data['provider'];
        $aliases = $this->data['agents'] ?? [];
        $secrets = [];

        foreach ($aliases as $role => $remoteId) {
            $secrets[$remoteId] = $this->data['tool_tokens'][$role];
        }

        return array_intersect_key($account, array_flip(['api_key', 'webhook_secret', 'project_id', 'model', 'delegation_model'])) + [
            'driver' => $this->provider(), 'tenant' => $this->row->tenant,
            'tool_agents' => $aliases, 'tool_secrets' => $secrets,
        ];
    }

    public function carrierAccount(): array
    {
        return ['tenant' => $this->row->tenant] + array_intersect_key($this->data['line'], array_flip([
            'sip_url', 'sip_username', 'sip_password',
        ]));
    }

    public function line(): array
    {
        $line = $this->data['line'];
        $ingress = ['driver' => $this->provider(), 'account' => $this->alias('voice')];
        if ($this->provider() === 'elevenlabs') {
            $ingress['identity'] = $this->data['agents']['receptionist'] ?? null;
        }

        return [
            'tenant' => $this->row->tenant,
            'owner' => $this->data['owner'],
            'did' => $line['did'],
            'caller_id' => $line['caller_id'] ?? $line['did'],
            'carrier_account' => $this->alias('carrier'),
            'inbound' => $this->inbound(),
            'outbound' => $this->outbound(),
            'third_party' => $line['third_party'] ?? false,
            'ingress' => $this->inbound() ? $ingress : [],
            'phone_ids' => $this->provider() === 'elevenlabs' ? [$this->alias('voice') => $this->data['provider']['phone_id']] : [],
            'inbound_cdr_trunk' => $line['inbound_cdr_trunk'] ?? null,
            'outbound_cdr_trunk' => $line['outbound_cdr_trunk'] ?? null,
        ];
    }

    public function settings(): array
    {
        $durations = array_map(fn (string $role): int => $this->data[$role]['max_duration_seconds'], $this->roles());
        $policy = $this->outbound() ? $this->data['policy'] : ['urgent_callback' => false, 'digest_at' => null];

        return [
            'policy' => $policy + ['max_duration_seconds' => max($durations)],
            'owner' => $this->data['owner'],
            'voice_account' => $this->alias('voice'),
            'carrier_account' => $this->alias('carrier'),
            'line' => $this->alias('line'),
        ];
    }

    public function agentName(string $role): string
    {
        return $this->data[$role]['name'].' ['.strtolower($this->row->id).'-'.$role.']';
    }
}
