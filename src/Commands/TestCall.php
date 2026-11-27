<?php

namespace Bramato\VoiceAgent\Commands;

use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Notifications;
use Illuminate\Console\Command;

final class TestCall extends Command
{
    protected $signature = 'voice-agent:test-call {tenant} {recipient} {profile} {--authorized : The recipient authorized this test}';

    protected $description = 'Queue a test call to an explicitly allowlisted verified user';

    public function handle(Notifications $notifications): int
    {
        $tenant = $this->argument('tenant');
        $recipient = $this->argument('recipient');
        if (!$this->option('authorized') || !config('voice-agent.outbound_enabled')
            || !in_array($recipient, config('voice-agent.test_recipients', [])[$tenant] ?? [], true)) {
            $this->error('Test calls require an allowlisted recipient, authorization and enabled outbound calls.');

            return self::FAILURE;
        }

        $this->line($notifications->schedule(
            $tenant, 'self', $recipient, $this->argument('profile'), [], 'test-'.Data::id(),
        ));

        return self::SUCCESS;
    }
}
