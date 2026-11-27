<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\TenantResolver;
use Illuminate\Http\Response;

final class ConfirmBriefing
{
    public function __construct(private readonly TenantResolver $tenant, private readonly CallLifecycle $calls) {}

    public function __invoke(string $call): Response
    {
        $actor = $this->tenant->actor();
        abort_unless($actor !== null, 401);
        abort_unless($this->calls->confirm($call, $this->tenant->tenant(), $actor), 404);

        return response()->noContent();
    }
}
