<?php

namespace Bramato\VoiceAgent\Drivers;

use Bramato\VoiceAgent\Contracts\SidebandTransport;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\SessionLease;
use Illuminate\Support\Facades\DB;

use function Amp\delay;

final class OpenAiSession
{
    public function __construct(
        private readonly OpenAiLive $driver,
        private readonly SidebandTransport $transport,
        private readonly SessionLease $leases,
        private readonly CallLifecycle $calls,
        private readonly OpenAiEvents $events,
    ) {}

    public function run(object $call, callable $stopping): void
    {
        $token = bin2hex(random_bytes(24));
        if (!$this->leases->acquire($call->id, $token)) {
            return;
        }
        DB::table('voice_calls')->where('id', $call->id)->update(['lease_token' => $token]);

        try {
            $this->monitor($call, $token, $stopping);
        } finally {
            DB::table('voice_calls')->where(['id' => $call->id, 'lease_token' => $token])->update(['lease_token' => null]);
            $this->leases->release($call->id, $token);
        }
    }

    private function monitor(object $call, string $token, callable $stopping): void
    {
        $retryUntil = microtime(true) + config('voice-agent.sideband_reconnect_seconds');
        $renewAt = microtime(true) + 3;
        $hangupAt = null;
        $drainUntil = null;
        $attachment = $this->driver->attachment($call);

        while (!$stopping() && $attachment !== null && microtime(true) < $retryUntil) {
            $socket = null;
            try {
                $socket = $this->transport->connect(...$attachment);
                if ($call->direction === 'inbound' && $call->status === 'unknown') {
                    $this->calls->apply($call->id, 'connected', lease: $token);
                }
                $this->events->greet($socket, $call, $token);
                $retryUntil = microtime(true) + config('voice-agent.sideband_reconnect_seconds');

                while (!$stopping()) {
                    $now = microtime(true);
                    if ($now >= $renewAt) {
                        if (!$this->leases->renew($call->id, $token)) {
                            return;
                        }
                        $renewAt = $now + 3;
                    }
                    $state = DB::table('voice_calls')->where('id', $call->id)->first(['status', 'deadline_at']);
                    if (!$state) {
                        return;
                    }
                    if (!in_array($state->status, ['submitted', 'connected'], true)) {
                        $drainUntil ??= $now + 2;
                        if ($now >= $drainUntil) {
                            return;
                        }
                    }
                    if ($drainUntil === null && $state->deadline_at !== null && $state->deadline_at <= Data::now()->toDateTimeString() && $hangupAt === null) {
                        $socket->send(['type' => 'session.close', 'event_id' => 'close_'.$call->id]);
                        $hangupAt = $now + 3;
                    }
                    if ($hangupAt !== null && $now >= $hangupAt) {
                        break 2;
                    }

                    $event = $socket->receive(0.25);
                    if ($event === null) {
                        if ($drainUntil !== null) {
                            return;
                        }
                        break;
                    }
                    $this->events->handle($socket, $call, $token, $event);
                    if (($event['type'] ?? null) === 'session.closed') {
                        return;
                    }
                    $this->events->sendReady($socket, $call->id, $token);
                    $retryUntil = $now + config('voice-agent.sideband_reconnect_seconds');
                }
            } catch (\Amp\Http\Client\HttpException|\Amp\Websocket\WebsocketException|\Amp\CancelledException) {
                // Reconnect within the bounded sideband recovery window.
            } finally {
                $socket?->close();
            }

            if (!$this->leases->renew($call->id, $token)) {
                return;
            }
            delay(0.25);
        }

        if (!$stopping() && $this->leases->renew($call->id, $token)) {
            $this->driver->hangup($call);
            $this->calls->apply($call->id, 'unknown', ['reason' => 'sideband_disconnected'], $token);
        }
    }
}
