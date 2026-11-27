<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class OpenRouter
{
    public function __construct(
        private readonly VoiceConfigurationResolver $configuration,
        private readonly UsageLedger $ledger,
    ) {}

    public function delegate(?object $call, string $task, string $text, string $invocation): array
    {
        if (!$call || !in_array($call->status, ['submitted', 'connected'], true)) {
            return ['error' => 'inactive_call'];
        }
        $profile = Data::array($call->configuration);
        $id = $profile['llm_account'];
        $account = $id === null ? null : $this->configuration->account('llm', $id);
        $model = $profile['llm_model'] ?? $account['model'] ?? null;
        if (empty($account['api_key']) || !$model || !isset($profile['llm_tasks'][$task])
            || (isset($account['models']) && !in_array($model, $account['models'], true))) {
            return ['error' => 'delegation_unavailable'];
        }

        try {
            $response = Http::acceptJson()->asJson()->withoutRedirecting()->withToken($account['api_key'])
                ->connectTimeout(2)->timeout(6)->post('https://openrouter.ai/api/v1/chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $profile['llm_tasks'][$task]],
                        ['role' => 'user', 'content' => $text],
                    ],
                    'max_tokens' => 256,
                ]);
        } catch (ConnectionException) {
            return ['error' => 'delegation_ambiguous'];
        }
        if (!$response->successful()) {
            return ['error' => 'delegation_failed'];
        }

        $id = Data::identifier($response->json('id')) ?? Data::key('execution', $invocation);
        foreach (['prompt_tokens' => 'input_tokens', 'completion_tokens' => 'output_tokens'] as $field => $unit) {
            $this->ledger->record($call->id, [
                'component' => 'llm', 'provider' => 'openrouter', 'source' => 'generation',
                'remote_id' => $id, 'status' => $response->json('usage.'.$field) === null ? 'unavailable' : 'confirmed',
                'quantity' => $response->json('usage.'.$field), 'unit' => $unit, 'attribute_at_observation' => true,
                'cost' => $field === 'prompt_tokens' ? $response->json('usage.cost') : null,
                'currency' => $field === 'prompt_tokens' ? 'USD' : null,
            ]);
        }

        $result = $response->json('choices.0.message.content');

        return is_string($result) ? ['result' => mb_substr($result, 0, 1500)] : ['error' => 'empty_delegation_result'];
    }
}
