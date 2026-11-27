<?php

namespace Bramato\VoiceAgent\Jobs;

use Bramato\VoiceAgent\Drivers\OpenAiLive;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\IncomingCalls;
use Bramato\VoiceAgent\UsageLedger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ProcessWebhook implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $eventId) {}

    public function handle(IncomingCalls $incoming, CallLifecycle $calls, OpenAiLive $openAi, UsageLedger $ledger): void
    {
        $event = DB::table('voice_events')->where('id', $this->eventId)->first();
        if (!$event || !in_array($event->outcome, ['pending', 'unmatched'], true)) {
            return;
        }
        $data = Data::array(Crypt::decryptString($event->payload));

        if ($event->driver === 'openai_live') {
            $this->accept($event, $data, $incoming, $calls, $openAi);

            return;
        }

        $call = $incoming->elevenLabs($event->account, $data);
        if ($call === null) {
            $this->finish('unmatched');

            return;
        }

        $calls->apply($call->id, $data['state'] ?? 'submitted', $data);
        $ledger->observeElevenLabs($call->id, $data);
        $this->finish('processed');
    }

    private function accept(object $event, array $data, IncomingCalls $incoming, CallLifecycle $calls, OpenAiLive $driver): void
    {
        $received = Carbon::parse($event->received_at, 'UTC');
        $start = isset($data['created_at']) && $data['created_at'] < $received->timestamp
            ? $received->setTimestamp($data['created_at'])
            : $received;
        $deadline = $start->addSeconds(config('voice-agent.inbound_accept_seconds'));
        $remaining = (int) ceil(Data::now()->diffInSeconds($deadline));
        if ($remaining < 1) {
            $this->finish('expired');

            return;
        }

        $call = $incoming->inbound('openai_live', $event->account, $data);
        if (!$call) {
            $driver->reject($event->account, $data['remote_id']);
            $this->finish('rejected');

            return;
        }

        $claimed = DB::table('voice_calls')->where(['id' => $call->id, 'status' => 'pending'])
            ->update(['status' => 'accepting', 'updated_at' => Data::now()]);
        if ($claimed) {
            $state = $driver->accept($call, $remaining);
            $calls->apply($call->id, $state, ['reason' => $state === 'unknown' ? 'acceptance_ambiguous' : null]);
        }

        $this->finish('processed');
    }

    private function finish(string $outcome): void
    {
        DB::table('voice_events')->where('id', $this->eventId)->whereIn('outcome', ['pending', 'unmatched'])
            ->update(['outcome' => $outcome, 'processed_at' => Data::now()]);
    }
}
