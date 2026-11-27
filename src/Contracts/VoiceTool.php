<?php

namespace Bramato\VoiceAgent\Contracts;

use Bramato\VoiceAgent\Support\ToolContext;

interface VoiceTool
{
    public function description(): string;

    /** JSON Schema describing this tool's arguments. */
    public function parameters(): array;

    /** Laravel validation rules for the same arguments. */
    public function rules(): array;

    public function requiresConfirmedCaller(): bool;

    /** Return a structured result suitable for the current voice session. */
    public function handle(array $arguments, ToolContext $context): array;
}
