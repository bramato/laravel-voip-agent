<?php

namespace Bramato\VoiceAgent\Support;

use Illuminate\Support\Facades\Redis;

final class SessionLease
{
    private const TTL = 15;

    public function acquire(string $id, string $token): bool
    {
        return $this->run("return redis.call('SET', KEYS[1], ARGV[1], 'NX', 'EX', ARGV[2]) and 1 or 0", $id, $token);
    }

    public function renew(string $id, string $token): bool
    {
        return $this->run("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('EXPIRE', KEYS[1], ARGV[2]) end return 0", $id, $token);
    }

    public function release(string $id, string $token): void
    {
        $this->run("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0", $id, $token);
    }

    private function run(string $script, string $id, string $token): bool
    {
        return (bool) Redis::connection(config('voice-agent.redis_connection'))
            ->eval($script, 1, 'voice-agent:session:'.$id, $token, self::TTL);
    }
}
