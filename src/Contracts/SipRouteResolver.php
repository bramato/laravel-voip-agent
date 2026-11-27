<?php

namespace Bramato\VoiceAgent\Contracts;

interface SipRouteResolver
{
    /**
     * Resolve the route for an outbound OpenAI attempt through an application-controlled SIP bridge.
     * The bridge can associate the attempt token with its DIDWW CDR reference.
     *
     * @return array{sip_url: string, sip_username: string, sip_password: string}
     */
    public function route(string $carrierAccount, string $callId, string $attemptToken): array;
}
