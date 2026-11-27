<?php

namespace Bramato\VoiceAgent\Jobs;

use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\ToolRegistry;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class RunTool implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $call,
        public readonly string $tool,
        public readonly array $arguments,
        public readonly string $invocation,
        public readonly string $lease,
    ) {}

    public function handle(ToolRegistry $registry): void
    {
        $result = $registry->run($this->call, $this->tool, $this->arguments, $this->invocation, $this->lease);
        Cache::store(config('voice-agent.cache_store'))->put(
            $this->key(),
            Crypt::encryptString(Data::json($result)),
            60,
        );
    }

    public function key(): string
    {
        return 'voice-agent:tool:'.Data::key($this->call, $this->invocation, $this->lease);
    }
}
