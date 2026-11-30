<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ElevenLabsTools
{
    public function __construct(
        private readonly VoiceConfigurationResolver $accounts,
        private readonly IncomingCalls $incoming,
        private readonly CallLifecycle $calls,
        private readonly ToolRegistry $tools,
    ) {}

    public function __invoke(Request $request, string $account, string $agent, string $tool): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 32 * 1024, 413);
        $config = $this->accounts->account('voice', $account);
        $agent = $config['tool_agents'][$agent] ?? $agent;
        $secret = $config['tool_secrets'][$agent] ?? '';
        abort_unless(
            ($config['driver'] ?? null) === 'elevenlabs' && is_string($secret) && $secret !== ''
                && hash_equals($secret, (string) $request->bearerToken()),
            401,
        );

        $body = json_decode($request->getContent(), true);
        abort_unless(is_array($body), 400);
        $args = $body['arguments'] ?? ($tool === 'get_briefing' ? [] : null);
        abort_unless(is_array($args), 400);
        $evidence = [
            'remote_id' => Data::identifier($body['conversation_id'] ?? null),
            'sip_id' => Data::identifier($body['sip_call_id'] ?? null),
            'token' => Data::attemptToken($request->header('X-Voice-Attempt')),
            'called' => is_string($body['called'] ?? null) ? Data::phone($body['called']) : null,
            'agent' => $agent,
            'caller' => is_string($body['caller'] ?? null) ? Data::phone($body['caller']) : null,
        ];
        abort_unless($evidence['remote_id'] !== null && $evidence['sip_id'] !== null, 422);

        $call = $this->incoming->elevenLabs($account, $evidence, $evidence['called'] !== null);
        abort_unless($call, 404);
        $this->calls->apply($call->id, 'connected', $evidence);
        ksort($args);
        $invocation = Data::identifier($body['invocation_id'] ?? null) ?? Data::key($tool, Data::json($args));

        return response()->json($this->tools->run($call->id, $tool, $args, $invocation));
    }
}
