<?php

namespace Bramato\VoiceAgent\Jobs;

use Bramato\VoiceAgent\Drivers\Drivers;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\UsageLedger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ReconcileCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $callId) {}

    public function handle(Drivers $drivers, CallLifecycle $calls, UsageLedger $ledger): void
    {
        $call = DB::table('voice_calls')->where('id', $this->callId)->first();
        if (!$call || !in_array($call->status, ['submitted', 'connected', 'unknown'], true)) {
            return;
        }

        $data = $drivers->get($call->driver)->observe($call);
        if (isset($data['state'])) {
            $calls->apply($call->id, $data['state'], $data);
            $ledger->observeElevenLabs($call->id, $data);
        } elseif ($call->driver === 'elevenlabs' && $call->deadline_at !== null
            && $call->deadline_at <= Data::now()->toDateTimeString() && $call->status !== 'unknown') {
            $calls->apply($call->id, 'unknown', ['reason' => 'callback_missing']);
        }

        DB::table('voice_calls')->where('id', $call->id)->update(['reconciled_at' => Data::now()]);
    }
}
