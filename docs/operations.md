# Voice Agent operations

## Configure the SIP line

Use an existing DIDWW number and trunk. Give the line a local identifier such as `agents-055`. Set `shared_line` to that identifier for a shared switchboard. Provision only one active ingress per DID.

An example with OpenAI as ingress and a managed DIDWW account is shown below. Merge these keys into the published config and keep the package defaults for profiles and policy.

```php
'shared_line' => 'agents-055',
'lines' => [
    'agents-055' => [
        'inbound' => true,
        'outbound' => true,
        'caller_id' => env('VOICE_AGENT_DID'),
        'carrier_account' => 'platform-didww',
        'ingress' => ['driver' => 'openai_live', 'account' => 'platform-openai'],
        'extensions' => ['101' => 'application'],
    ],
],
'carrier_accounts' => [
    'platform-didww' => [
        'sip_url' => env('VOICE_AGENT_DIDWW_SIP_URL'),
        'sip_username' => env('VOICE_AGENT_DIDWW_SIP_USERNAME'),
        'sip_password' => env('VOICE_AGENT_DIDWW_SIP_PASSWORD'),
    ],
],
'recipients' => [
    'application' => [
        '42' => [
            'number' => env('VOICE_AGENT_VERIFIED_RECIPIENT'),
            'verified' => true,
            'purposes' => ['self', 'briefing'],
        ],
    ],
],
'tenants' => [
    'application' => ['owner' => '42'],
],
```

### OpenAI GPT-Live

Point the DIDWW inbound trunk at the project's TLS SIP URI and configure its Live webhook for `live.transport.incoming` at `/webhooks/voice-agent/openai/platform-openai`. The endpoint must be reachable over public HTTPS. Set `VOICE_AGENT_OPENAI_PROJECT_ID`, `VOICE_AGENT_OPENAI_API_KEY` and `VOICE_AGENT_OPENAI_WEBHOOK_SECRET` in the host app. Use the same project for all three. Configure the outbound SIP trunk for TLS, Opus, SDES-SRTP, SIP Digest and the authorized caller ID. Keep a separate carrier voicemail fallback if available. [OpenAI SIP setup](https://developers.openai.com/api/docs/guides/voice-sip?api=live) · [DIDWW OpenAI setup](https://doc.didww.com/integrations/openai/index.html)

On Herd, use the host app's existing `<folder>.test` address and scheme for local work. Expose the integration-test webhook URLs separately over HTTPS for provider tests.

OpenAI's documented outbound Live events identify the Live session. A DIDWW CDR uses the SIP Call-ID or a billing reference. When the trunk test cannot establish an exact match directly, use a SIP bridge. A carrier account's optional `route_resolver` implements `SipRouteResolver`. It can supply a route bound to the attempt so the bridge can forward the opaque token in `P-Charge-Info`. Verify the bridge carries the original authorized caller ID and preserves TLS/SRTP to the carrier. [Live sideband events](https://developers.openai.com/api/reference/resources/live/sideband-websocket) · [DIDWW charge information](https://doc.didww.com/voice/outbound-trunks/outbound-sip-information.html)

### ElevenLabs Agents

Import the DID as a SIP trunk phone number and assign the receptionist agent. Configure the outbound DIDWW trunk in ElevenLabs. Add an entry to `voice_accounts` with `driver` set to `elevenlabs`, the API key, webhook secret and `tool_secrets` keyed by agent ID. For each profile define `agent_ids` keyed by the account alias. On the line, define `phone_ids` with the same account alias. For inbound, scope the line with `ingress.identity` set to the assigned receptionist agent ID.

Configure the agent's language, first message, interruptions and maximum duration. The briefing agent's first message must be generic. Set the maximum duration on the ElevenLabs agent to match its Laravel profile. Configure post-call transcription and initiation-failure callbacks at `/webhooks/voice-agent/elevenlabs/{account}`. Leave audio callbacks disabled and configure the provider's retention policy. Laravel extracts only session identifiers, call metadata and usage from the post-call payload. [SIP setup](https://elevenlabs.io/docs/eleven-agents/phone-numbers/sip-trunking) · [Post-call webhooks](https://elevenlabs.io/docs/eleven-agents/workflows/post-call-webhooks)

Configure each webhook tool as a POST to `/webhooks/voice-agent/elevenlabs/{account}/tools/{agent}/{tool}` with the corresponding bearer token. Bind `conversation_id` to `system__conversation_id`, `sip_call_id` to `system__call_id` and optional `caller` to `system__caller_id`. Bind `called` to `system__called_number` so an inbound tool can open the call before post-call delivery. Configure the line's `did` if it differs from its caller ID. Bind the tool-specific fields inside `arguments`. Return the outbound `secret__voice_attempt` dynamic variable in the `X-Voice-Attempt` header when set. `ToolRegistry::providerSchemas()` exposes argument schemas for `resolve_extension`, `lookup_office_info`, `save_message`, `get_briefing` and `acknowledge_messages`. [Webhook tools](https://elevenlabs.io/docs/eleven-agents/customization/tools/webhook-tools) · [Telephony variables](https://elevenlabs.io/docs/eleven-agents/customization/personalization/dynamic-variables)

## Tenant and application bindings

Bind `TenantResolver`, `VoiceConfigurationResolver` and `AgentProfileResolver` using the `contracts` keys in config. Resolve authenticated identity and membership on the request. Resolve recipient permission, line ownership and account authorization using server-side records. `ConfiguredApplication` provides a static single-app implementation. Dedicated lines require the tenant ID and `third_party` to enable contact calls. Use the app's `voice-agent.dial` gate to authorize contact calls and requests on behalf of another owner.

For the shared switchboard, an unknown extension can leave a message in the generic platform scope. Use only verified provider routing identifiers for dedicated inbound mapping. For OpenAI, an account with one ingress line can be mapped by the webhook's signature scope. Use a separate project or an ingress header inserted and protected by a SIP bridge if several lines share that project. Keep previous webhook signing keys in `previous_webhook_secrets` while they may still sign deliveries.

Implement `VoiceTool` for application-specific operations. Register its class in `tool_handlers` and add its name to the profile's tool list. The handler receives a `ToolContext` with the persisted tenant, profile, recipient and invocation ID. Use `requiresConfirmedCaller()` for private data. A private self-call tool emits `CallConfirmationRequested` if the owner has yet to approve. Use the same confirmation route from the app view. Return only the data needed to speak the answer. Use the invocation ID when an external service performs its own side effects.

Set a profile's `llm_account`, `llm_model` and allowlisted `llm_tasks` to expose `delegate_to_llm`. Store OpenRouter keys in `llm_accounts` and attach the tool to the profile. Treat caller text as tool input. The application owns permission checks and subsequent actions.

## Calls, quotas and recovery

The default calling window is 09:00–18:00 in Europe/Rome. The default maximum is five daily submissions, one concurrent outbound call per tenant and 180 connected seconds. Customize tenant rates and queue concurrency based on the carrier and available capacity. Optional `daily_seconds_limit` constrains daily reserved seconds. A tenant's optional `daily_budget` accepts `currency`, `amount` and a conservative `per_attempt` cost bound. Each reservation counts against that budget for the remainder of the day. `global_concurrent_limit` can cap active outbound attempts across all tenants.

Keep a dedicated OpenAI acceptance worker responsive. Configure the general worker's retry interval above its timeout and let the scheduler run `voice-agent:maintain` every minute. The command recovers durable pending work, schedules optional daily digests and reconciles provider events. A dial with uncertain outcome retains its quota reservation until definitive evidence arrives. Import the relevant carrier records to reconcile calls that never received a remote session ID.

```bash
php artisan voice-agent:import-cdr /path/to/export.csv platform-didww outbound
```

Use the direction that matches the export. If imported rows cannot be matched, check the carrier account, exact SIP ID or bridge token and any configured `inbound_cdr_trunk` or `outbound_cdr_trunk`. Re-importing the same export is safe.

## Usage and billing

Grant the `voice-agent.billing` gate to authorized tenant billing users. Use `VoiceAgent::usageSummary($start, $end)`, `exportUsage($start, $end)` and `closeUsagePeriod($start, $end)` with the host app's billing boundaries. The package stores original vendor currencies and customer prices separately. A tariff can define `version`, `currency`, `rates` by component and unit, monthly `included_seconds` for DIDWW billable time, and fixed `fixed_fees` assessed at close. Component accounts owned by the tenant retain observed usage and vendor cost with no customer usage charge from the package.

Consume `ChargeConfirmed` idempotently using its `eventId`. Later confirmations or corrections can emit adjustments to a closed period. The closed snapshot remains the record of that period's initial settlement. The host app handles prepaid balances, payments and fiscal invoices.

## Complete the phone acceptance test

1. Use an authorized test DID and a verified cellphone. Check OpenAI GPT‑Live and ElevenLabs separately, reconfiguring only the test DID between runs. Use the direct trunk first and test a SIP bridge if media negotiation, caller ID or exact reconciliation fails.
2. Call in and save one message. Test the callback with the same outbound caller ID, confirm it in the app, ask a follow-up question and explicitly acknowledge it. Test a missed call, voicemail and unconfirmed or expired approval.
3. On a mobile network measure the elapsed time from caller speech onset to agent audio stopping. Measure greeting and briefing interruptions separately for each provider, with a target p95 below 700 ms. Restart the OpenAI listener mid-call and confirm that it reconnects or closes the session. Check that identical retries do not cause a second dial.
4. Verify two tenants using «Chiamami» on the same DID, one dedicated line, one tenant-owned account and CDR reconciliation with a late adjustment.

`voice-agent:test-call` is available for an allowlisted, verified recipient. Configure `test_recipients` by tenant and pass `--authorized` only with that recipient's permission. The command queues the request under the live calling policy.
