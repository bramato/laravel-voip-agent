<?php

namespace Bramato\VoiceAgent\Support;

use Illuminate\Http\Request;

final class WebhookSignature
{
    public static function valid(string $driver, Request $request, array $account): bool
    {
        $openAi = $driver === 'openai_live';
        $signature = $request->header($openAi ? 'webhook-signature' : 'ElevenLabs-Signature', '');
        if (strlen($signature) > 2048) {
            return false;
        }

        if ($openAi) {
            $timestamp = $request->header('webhook-timestamp', '');
            $id = Data::identifier($request->header('webhook-id'));
            if ($id === null) {
                return false;
            }
            $signatures = preg_split('/\s+/', $signature) ?: [];
            $message = $id.'.'.$timestamp.'.'.$request->getContent();
        } else {
            $parts = [];
            foreach (explode(',', $signature) as $part) {
                [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
                $parts[$key] = $value;
            }
            $timestamp = $parts['t'] ?? '';
            $signatures = [$parts['v0'] ?? ''];
            $message = $timestamp.'.'.$request->getContent();
        }

        if (!ctype_digit($timestamp) || abs(Data::now()->timestamp - (int) $timestamp) > config('voice-agent.webhook_tolerance_seconds')) {
            return false;
        }

        $secrets = [$account['webhook_secret'] ?? '', ...($account['previous_webhook_secrets'] ?? [])];
        foreach ($secrets as $secret) {
            if (!is_string($secret) || $secret === '') {
                continue;
            }
            $key = $openAi ? base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true) : $secret;
            if ($key === false || $key === '') {
                continue;
            }
            $hash = hash_hmac('sha256', $message, $key, $openAi);
            $expected = $openAi ? 'v1,'.base64_encode($hash) : $hash;
            foreach ($signatures as $received) {
                if (hash_equals($expected, $received)) {
                    return true;
                }
            }
        }

        return false;
    }
}
