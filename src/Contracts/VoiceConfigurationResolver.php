<?php

namespace Bramato\VoiceAgent\Contracts;

interface VoiceConfigurationResolver
{
    /** Return tenant settings, including permitted account and line overrides. */
    public function settings(string $tenant): array;

    /** Return the current credentials for a stable, authorized account reference. */
    public function account(string $component, string $id): ?array;

    public function line(string $id): ?array;

    /** Map an authenticated provider account and verified ingress identifiers to a single line. */
    public function inboundLine(string $driver, string $account, ?string $identity): ?string;

    public function extension(string $line, string $code): ?string;

    /** A currently verified, callable application recipient, or null. */
    public function recipient(string $tenant, string $kind, string $id): ?string;

    /** @return iterable<string> */
    public function tenants(): iterable;

    public function officeInfo(string $tenant, string $topic): ?string;
}
