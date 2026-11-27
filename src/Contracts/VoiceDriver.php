<?php

namespace Bramato\VoiceAgent\Contracts;

use Bramato\VoiceAgent\Drivers\DialResult;

interface VoiceDriver
{
    public function capabilities(): array;

    public function dial(object $call, string $correlation): DialResult;

    /** Return normalized, independently observed call metadata. */
    public function observe(object $call): ?array;
}
