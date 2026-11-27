<?php

namespace Bramato\VoiceAgent\Drivers;

use Bramato\VoiceAgent\Contracts\VoiceDriver;
use DomainException;

final class Drivers
{
    public function get(string $name): VoiceDriver
    {
        return match ($name) {
            'openai_live' => app(OpenAiLive::class),
            'elevenlabs' => app(ElevenLabs::class),
            default => throw new DomainException('Unknown voice driver.'),
        };
    }
}
