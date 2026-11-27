<?php

namespace Bramato\VoiceAgent\Contracts;

interface SidebandConnection
{
    /** Returns null on disconnect and an empty array on a receive timeout. */
    public function receive(float $timeout): ?array;

    public function send(array $event): void;

    public function close(): void;
}
