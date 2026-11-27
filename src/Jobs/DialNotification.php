<?php

namespace Bramato\VoiceAgent\Jobs;

use Bramato\VoiceAgent\Drivers\Drivers;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Notifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DialNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $requestId) {}

    public function handle(Notifications $notifications, Drivers $drivers, CallLifecycle $calls): void
    {
        $call = $notifications->claim($this->requestId);
        if ($call === null) {
            return;
        }

        $result = $drivers->get($call->driver)->dial($call, $call->token);
        $calls->apply($call->id, $result->state, $result->evidence());
    }
}
