# Laravel Voice Agent

Laravel Voice Agent connects an existing DIDWW line to an Italian-speaking receptionist and authenticated voice briefings. The same package can handle a single office or serve tenants with shared and dedicated lines.

## Install

Use Laravel 12 or 13, PHP 8.3 or newer, MySQL 8 and Redis. This repository can be used as a Composer path repository during development.

```bash
composer config repositories.voice-agent path /path/to/laravel-voip-agent
composer require bramato/laravel-voice-agent:@dev
php artisan vendor:publish --tag=voice-agent-config
php artisan vendor:publish --tag=voice-agent-migrations
php artisan migrate
```

In `config/voice-agent.php`, configure the carrier account, a line with its ingress account and at least one agent profile. Keep credentials in your application's environment or secret manager. Follow the [provider setup](docs/operations.md#configure-the-sip-line) and use `php artisan voice-agent:doctor` to check the database and workers. Outbound calling starts disabled and can be enabled after the line and recipients are configured.

## Guided setup

Use `POST /api/voice-agent/setup` to configure a tenant's line and agents from an app such as Nora. Each response describes the fields and actions for the current form. Follow the [setup API guide](docs/setup-api.md) to bind tenant authorization, render the forms and use the completed configuration.

## Request a call

Call the facade in the application's authenticated tenant context. Use the ID of an authorized profile and the ID of a verified recipient. Persist an idempotency key for each user action.

```php
use Bramato\VoiceAgent\VoiceAgent;

$requestId = VoiceAgent::requestSelfCall($agentId, auth()->id(), $actionId);
$status = VoiceAgent::status($requestId);
```

Use `requestOwnerBriefing($ownerId, $messageIds, $actionId)` for a briefing or `requestContactCall($agentId, $contactId, $actionId)` to call an approved contact from a dedicated line. The request is visible to other processes after commit. `submitted`, `connected` and briefing `acknowledged` represent separate events.

A receptionist collects and confirms the caller's name, number and reason for calling. A successful save emits `MessageSaved`. The app can present a message to an authorized user through `VoiceAgent::message($id)`.

The app hosts the confirmation view. Handle `BriefingConfirmationRequested` to show the active call to the owner, then POST to the named route `voice-agent.briefing.confirm` using the call ID and the app's authentication and CSRF setup. The approval opens access for that attempt. A separate spoken acknowledgement marks the briefing as read.

## Operate the package

Run these processes under the application's process manager. Run Laravel's scheduler once per minute.

```bash
php artisan queue:work redis --queue=voice-agent-inbound --sleep=0 --timeout=15
php artisan queue:work redis --queue=voice-agent --timeout=30
php artisan voice-agent:listen
php artisan voice-agent:doctor
```

The dedicated inbound queue and WebSocket listener are for OpenAI. ElevenLabs uses HTTPS tool requests and signed callbacks. In both cases Laravel manages permissions, messages, call status and billing. SIP media flows between the voice provider and the carrier, optionally through a separate SIP bridge.

Read the [operations guide](docs/operations.md) for carrier configuration, tenant bindings, reconciliation and the physical phone checks required before rollout.

## Test

```bash
composer install
composer test
```

The default suite uses SQLite and recorded or simulated provider events. Set `VOICE_AGENT_TEST_DB` to a dedicated local MySQL database and `VOICE_AGENT_TEST_REDIS=1` to also exercise independent quota workers and Redis leases. For application tests, `VoiceAgent::fake()` captures requests and returns IDs without dialing.
