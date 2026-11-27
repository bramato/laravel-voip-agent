<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Contracts\VoiceTool;
use Bramato\VoiceAgent\Events\BriefingAcknowledged;
use Bramato\VoiceAgent\Events\MessageSaved;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Configuration;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Notifications;
use Bramato\VoiceAgent\Support\ToolContext;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ToolRegistry
{
    public function __construct(
        private readonly VoiceConfigurationResolver $accounts,
        private readonly Configuration $configuration,
        private readonly Notifications $notifications,
        private readonly CallLifecycle $calls,
    ) {}

    public function providerSchemas(array $names): array
    {
        $schema = [
            'resolve_extension' => ['Find the office by extension.', ['code' => ['type' => 'string']]],
            'lookup_office_info' => ['Read public office information.', ['topic' => ['type' => 'string']]],
            'save_message' => ['Save the caller-confirmed message.', [
                'name' => ['type' => 'string'], 'number' => ['type' => 'string'],
                'summary' => ['type' => 'string'], 'urgent' => ['type' => 'boolean'], 'confirmed' => ['type' => 'boolean'],
            ]],
            'get_briefing' => ['Read the authorized briefing for this call.', []],
            'acknowledge_messages' => ['Mark this briefing read only on an explicit confirmation.', ['confirmed' => ['type' => 'boolean']]],
            'delegate_to_llm' => ['Run a configured text operation.', [
                'task' => ['type' => 'string'], 'text' => ['type' => 'string'],
            ]],
        ];

        $tools = [];
        foreach (array_intersect_key($schema, array_flip($names)) as $name => [$description, $properties]) {
            $tools[] = [
                'type' => 'function', 'name' => $name, 'description' => $description, 'strict' => true,
                'parameters' => [
                    'type' => 'object', 'properties' => (object) $properties,
                    'required' => array_keys($properties), 'additionalProperties' => false,
                ],
            ];
        }

        foreach (array_diff($names, array_keys($schema)) as $name) {
            $handler = $this->handler($name);
            if ($handler !== null) {
                $tools[] = [
                    'type' => 'function', 'name' => $name, 'description' => $handler->description(),
                    'parameters' => $handler->parameters(),
                ];
            }
        }

        return $tools;
    }

    public function invocationKey(string $tool, string $invocation): string
    {
        return Data::key($tool, $invocation);
    }

    public function result(string $id, string $tool, string $invocation): ?array
    {
        $saved = DB::table('voice_tool_runs')->where([
            'call_id' => $id,
            'invocation' => $this->invocationKey($tool, $invocation),
        ])->value('result');

        return $saved === null ? null : Data::array(Crypt::decryptString($saved));
    }

    public function execute(string $id, string $tool, array $args, string $invocation, ?string $lease = null): array
    {
        $handler = in_array($tool, [
            'resolve_extension', 'lookup_office_info', 'save_message', 'get_briefing', 'acknowledge_messages', 'delegate_to_llm',
        ], true) ? null : $this->handler($tool);
        $rules = match ($tool) {
            'resolve_extension' => ['code' => ['required', 'string', 'regex:/^[0-9]{1,8}$/D']],
            'lookup_office_info' => ['topic' => ['required', 'string', 'max:100']],
            'save_message' => [
                'name' => ['required', 'string', 'max:120'], 'number' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/D'],
                'summary' => ['required', 'string', 'max:1000'], 'urgent' => ['required', 'boolean'], 'confirmed' => ['required', 'boolean'],
            ],
            'get_briefing' => [],
            'acknowledge_messages' => ['confirmed' => ['required', 'boolean']],
            'delegate_to_llm' => ['task' => ['required', 'string', 'max:80'], 'text' => ['required', 'string', 'max:2000']],
            default => $handler?->rules(),
        };
        if ($rules === null || array_diff_key($args, $rules) !== [] || Validator::make($args, $rules)->fails()) {
            return ['error' => 'invalid_arguments'];
        }

        return DB::transaction(function () use ($id, $tool, $args, $invocation, $lease, $handler): array {
            $call = DB::table('voice_calls')->where('id', $id)->lockForUpdate()->first();
            if (!$call || !in_array($call->status, ['connected', 'submitted'], true)
                || ($lease !== null && $call->lease_token !== $lease)
                || ($call->deadline_at !== null && $call->deadline_at <= Data::now()->toDateTimeString())) {
                return ['error' => 'inactive_call'];
            }
            $config = Data::array($call->configuration);
            if (!in_array($tool, $config['tools'], true)) {
                return ['error' => 'tool_forbidden'];
            }

            $briefing = in_array($tool, ['get_briefing', 'acknowledge_messages'], true);
            $notification = $briefing ? DB::table('voice_notifications')->where([
                'id' => $call->notification_id, 'tenant' => $call->tenant, 'kind' => 'briefing',
            ])->lockForUpdate()->first() : null;
            if ($briefing && (!$notification || $notification->expires_at <= Data::now()->toDateTimeString())) {
                return ['error' => 'briefing_unavailable'];
            }
            if ($briefing && $call->confirmed_at === null) {
                $this->calls->offerConfirmation($call->id);

                return ['error' => 'confirmation_required'];
            }

            if ($handler?->requiresConfirmedCaller() && $call->confirmed_at === null) {
                $this->calls->offerConfirmation($call->id, true);

                return ['error' => 'confirmation_required'];
            }

            $saved = $this->result($id, $tool, $invocation);
            if ($saved !== null) {
                return $saved;
            }

            $result = match ($tool) {
                'resolve_extension' => $this->routeExtension($call, $config, $args['code']),
                'lookup_office_info' => $this->officeInfo($call, $args['topic']),
                'save_message' => $this->saveMessage($call, $config, $args),
                'get_briefing' => $this->briefing($call, $notification),
                'acknowledge_messages' => $this->acknowledge($call, $notification, $args['confirmed'] === true),
                'delegate_to_llm' => ['delegation' => isset($config['llm_tasks'][$args['task']]) ? 'scheduled' : 'unavailable'],
                default => $this->runAppTool($handler, $call, $args, $invocation),
            };
            if ($tool !== 'delegate_to_llm' || $result['delegation'] === 'unavailable') {
                if (isset($result['error'])) {
                    DB::table('voice_calls')->where('id', $id)->increment('tool_failures');
                }
                $this->saveResult($id, $tool, $invocation, $result);

                return $result;
            }

            $this->saveResult($id, $tool, $invocation, ['error' => 'delegation_in_progress']);

            return ['run_delegation' => true];
        }, 3);
    }

    public function run(string $id, string $tool, array $args, string $invocation, ?string $lease = null): array
    {
        $result = $this->execute($id, $tool, $args, $invocation, $lease);
        if (!isset($result['run_delegation'])) {
            return $result;
        }

        $call = DB::table('voice_calls')->where('id', $id)->first();
        $result = app(OpenRouter::class)->delegate($call, $args['task'], $args['text'], $invocation);
        DB::table('voice_tool_runs')->where([
            'call_id' => $id, 'invocation' => $this->invocationKey($tool, $invocation),
        ])->update(['result' => Crypt::encryptString(Data::json($result))]);

        return $result;
    }

    private function handler(string $tool): ?VoiceTool
    {
        $class = config('voice-agent.tool_handlers', [])[$tool] ?? null;
        if ($class === null || !is_a($class, VoiceTool::class, true)) {
            return null;
        }

        return app($class);
    }

    private function runAppTool(VoiceTool $handler, object $call, array $arguments, string $invocation): array
    {
        $notification = $call->notification_id === null ? null
            : DB::table('voice_notifications')->where(['id' => $call->notification_id, 'tenant' => $call->tenant])->first();
        if ($call->direction === 'inbound' && !$call->routing_closed) {
            return ['error' => 'routing_required'];
        }

        return $handler->handle($arguments, new ToolContext(
            $call->id, $call->tenant, $call->direction, Data::array($call->configuration)['profile'],
            $notification?->recipient, $call->confirmed_at !== null, $invocation,
        ));
    }

    private function routeExtension(object $call, array $config, string $code): array
    {
        if ($call->direction !== 'inbound' || !$config['shared'] || $call->routing_closed) {
            return ['routed' => false];
        }
        $tenant = $this->accounts->extension($call->line, $code);
        if ($tenant === null || $tenant === config('voice-agent.platform_tenant')) {
            return ['routed' => false];
        }

        try {
            $tenantConfig = $this->configuration->resolve($tenant, $config['profile'], 'inbound', $call->line);
        } catch (DomainException) {
            return ['routed' => false];
        }
        if ($tenantConfig['driver'] !== $call->driver || $tenantConfig['voice_account'] !== $call->account
            || $tenantConfig['agent_id'] !== $config['agent_id']) {
            return ['routed' => false];
        }

        $config = array_replace($config, array_intersect_key($tenantConfig, array_flip(['owner', 'tariff', 'byok'])));
        $config['tools'] = array_values(array_intersect($config['tools'], $tenantConfig['tools']));
        $config['routed_profile_version'] = $tenantConfig['version'];
        DB::table('voice_calls')->where('id', $call->id)->update([
            'tenant' => $tenant, 'configuration' => Data::json($config),
            'routed_at' => Data::now(), 'routing_closed' => true,
        ]);

        return ['routed' => true];
    }

    private function officeInfo(object $call, string $topic): array
    {
        $info = $call->direction === 'inbound' && $call->routing_closed
            ? $this->accounts->officeInfo($call->tenant, $topic)
            : null;

        return ['information' => $info];
    }

    private function saveMessage(object $call, array $config, array $arguments): array
    {
        if ($call->direction !== 'inbound' || $arguments['confirmed'] !== true) {
            return ['error' => 'message_not_confirmed'];
        }
        $id = DB::table('voice_messages')->where('call_id', $call->id)->value('id');
        if ($id !== null) {
            return ['saved' => true, 'message_id' => $id];
        }

        $now = Data::now();
        $id = Data::id();
        $owner = $config['owner'] === null ? null : (string) $config['owner'];
        $urgent = $arguments['urgent'] === true;
        DB::table('voice_messages')->insertOrIgnore([
            'id' => $id, 'call_id' => $call->id, 'tenant' => $call->tenant, 'owner' => $owner,
            'content' => Crypt::encryptString(Data::json([
                'name' => $arguments['name'], 'number' => $arguments['number'], 'summary' => $arguments['summary'],
            ])),
            'urgent' => $urgent, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('voice_calls')->where('id', $call->id)->update(['routing_closed' => true]);
        if ($urgent && $owner !== null && $this->configuration->policy($call->tenant)['urgent_callback']) {
            try {
                $this->notifications->schedule($call->tenant, 'briefing', $owner, 'owner_briefing', [$id], 'urgent-'.$id);
            } catch (DomainException) {
                // The intake remains available when the host has no eligible callback route.
            }
        }
        event(new MessageSaved($call->id, $call->tenant, $id));

        return ['saved' => true, 'message_id' => $id];
    }

    private function briefing(object $call, object $notification): array
    {
        $messages = $this->messageQuery($call, $notification)->get(['id', 'content', 'urgent']);
        if ($messages->isEmpty()) {
            return ['error' => 'briefing_unavailable'];
        }

        DB::table('voice_calls')->where('id', $call->id)->update(['briefing_read_at' => Data::now()]);

        return ['messages' => $messages->map(fn (object $message) => [
            'id' => $message->id, 'urgent' => (bool) $message->urgent,
        ] + Data::array(Crypt::decryptString($message->content)))->all()];
    }

    private function acknowledge(object $call, object $notification, bool $confirmed): array
    {
        if (!$confirmed || $call->briefing_read_at === null) {
            return ['error' => 'acknowledgement_required'];
        }
        if ($notification->status === 'acknowledged') {
            return ['acknowledged' => true];
        }

        $now = Data::now();
        $this->messageQuery($call, $notification)->whereNull('acknowledged_at')->update(['acknowledged_at' => $now, 'updated_at' => $now]);
        $this->notifications->update($notification->id, ['status' => 'acknowledged']);
        event(new BriefingAcknowledged($call->id, $call->tenant, $notification->id));

        return ['acknowledged' => true];
    }

    private function messageQuery(object $call, object $notification): \Illuminate\Database\Query\Builder
    {
        return DB::table('voice_messages')->where(['tenant' => $call->tenant, 'owner' => $notification->recipient])
            ->whereIn('id', Data::array($notification->message_ids));
    }

    private function saveResult(string $id, string $tool, string $invocation, array $result): void
    {
        DB::table('voice_tool_runs')->insert([
            'id' => Data::id(), 'call_id' => $id, 'invocation' => $this->invocationKey($tool, $invocation),
            'tool' => $tool, 'result' => Crypt::encryptString(Data::json($result)), 'created_at' => Data::now(),
        ]);
    }
}
