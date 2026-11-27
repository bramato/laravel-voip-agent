<?php

namespace Bramato\VoiceAgent\Commands;

use Amp\Future;
use Bramato\VoiceAgent\Drivers\OpenAiSession;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use function Amp\async;
use function Amp\delay;

final class Listen extends Command
{
    protected $signature = 'voice-agent:listen {--once : Check for active sessions once}';

    protected $description = 'Maintain server-side OpenAI WebSockets for active SIP calls';

    public function handle(): int
    {
        $stopping = false;
        if (defined('SIGTERM')) {
            $this->trap([SIGINT, SIGTERM], function () use (&$stopping): void {
                $stopping = true;
            });
        }

        $sessions = [];
        do {
            Cache::store(config('voice-agent.cache_store'))->put('voice-agent:sideband-heartbeat', Data::now()->timestamp, 15);
            foreach ($sessions as $id => $future) {
                if ($future->isComplete()) {
                    $future->await();
                    unset($sessions[$id]);
                }
            }

            $available = max(0, config('voice-agent.sideband_capacity', 100) - count($sessions));
            if ($available > 0) {
                $query = DB::table('voice_calls')->where('driver', 'openai_live')->whereNotNull('remote_id')
                    ->where(function ($query): void {
                        $query->whereIn('status', ['submitted', 'connected'])
                            ->orWhere(fn ($query) => $query->where(['direction' => 'inbound', 'status' => 'unknown', 'reason' => 'acceptance_ambiguous']));
                    });
                if ($sessions !== []) {
                    $query->whereNotIn('id', array_keys($sessions));
                }
                foreach ($query->orderBy('created_at')->limit($available)->get() as $call) {
                    $sessions[$call->id] = async(function () use ($call, &$stopping): void {
                        app(OpenAiSession::class)->run($call, function () use (&$stopping): bool {
                            return $stopping;
                        });
                    });
                }
            }

            delay(0.15);
            if ($this->option('once')) {
                $stopping = true;
            }
        } while (!$stopping);

        Future\await($sessions);

        return self::SUCCESS;
    }
}
