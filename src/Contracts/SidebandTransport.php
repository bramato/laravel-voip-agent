<?php

namespace Bramato\VoiceAgent\Contracts;

interface SidebandTransport
{
    public function connect(string $url, array $headers): SidebandConnection;
}
