<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class SetupWizard
{
    public function __construct(
        private SetupStore $store,
        private SetupForm $form,
        private ElevenLabsProvisioner $elevenLabs,
        private VoiceConfigurationResolver $configuration,
    ) {}

    /** @return array{array, int} */
    public function exchange(string $tenant, string $actor, array $request): array
    {
        try {
            [$setup, $status, $errors, $work] = DB::transaction(fn () => $this->prepare($tenant, $actor, $request), 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->getConnectionName() !== DB::connection()->getName()
                || ($request['step'] ?? null) !== 'review') {
                throw $exception;
            }
            $row = DB::transaction(fn () => $this->store->draft($tenant), 3);

            return [$this->response(new Installation($row, $this->store->decode($row)), $actor, [
                'confirm' => ['Il numero o il progetto OpenAI è già riservato da una configurazione in ingresso.'],
            ]), 409];
        }

        if ($work !== null) {
            $result = $this->elevenLabs->run($setup, $work);
            [$setup, $status] = DB::transaction(fn () => $this->finishRemote($setup, $result), 3);
        }

        return [$this->response($setup, $actor, $errors), $status];
    }

    private function prepare(string $tenant, string $actor, array $request): array
    {
        $row = $this->store->draft($tenant);
        $data = $this->store->decode($row);

        if ($row->operation !== null && $row->claimed_at <= Data::now()->subMinute()->toDateTimeString()) {
            $row = $this->store->update($row, [
                'operation' => null, 'claimed_at' => null, 'revision' => $row->revision + 1,
                'issue' => str_starts_with($row->step, 'create_') ? 'remote_result_unknown' : 'provider_unavailable',
            ]);
        }
        $setup = new Installation($row, $data);
        $action = $request['action'] ?? 'resume';
        if ($row->operation !== null) {
            return [$setup, 202, [], null];
        }
        if ($action === 'resume') {
            return [$setup, 200, [], null];
        }
        if ($request['id'] !== $row->id) {
            return [$setup, 409, ['_step' => ['Il wizard aperto appartiene a un altro contesto. Apri la configurazione restituita dal server.']], null];
        }
        if ($row->published_at !== null) {
            return [$setup, 200, [], null];
        }
        if ((int) $request['revision'] !== (int) $row->revision || $request['step'] !== $row->step) {
            return [$setup, 409, ['_step' => ['La configurazione è cambiata. Usa il passaggio restituito dal server.']], null];
        }

        if ($action === 'back') {
            $previous = $this->mayGoBack($setup) ? $this->form->previous($setup) : null;
            if ($previous === null) {
                return [$setup, 409, ['_step' => ['Completa l’operazione corrente prima di cambiare passaggio.']], null];
            }
            $row = $this->store->update($row, [
                'step' => $previous, 'revision' => $row->revision + 1, 'issue' => null,
                'inbound_did' => null, 'inbound_openai_project' => null,
            ]);

            return [new Installation($row, $data), 200, [], null];
        }

        [$values, $errors] = $this->form->validate($setup, $request['values'] ?? []);
        if ($errors !== []) {
            return [$setup, 422, $errors, null];
        }

        if (!$this->form->local($row->step)) {
            if (str_starts_with($row->step, 'create_') && empty($data['tool_tokens'][substr($row->step, 7)])) {
                $data['tool_tokens'][substr($row->step, 7)] = bin2hex(random_bytes(32));
            }
            $row = $this->store->update($row, [
                'data' => $this->store->encode($data), 'operation' => bin2hex(random_bytes(24)), 'claimed_at' => Data::now(),
            ]);

            return [new Installation($row, $data), 202, [], $values];
        }

        if ($row->step === 'purpose' && isset($data['purpose']) && $data['purpose'] !== $values) {
            $data = [];
        }
        $data[$row->step] = $values;
        $attributes = [];
        if ($row->step === 'review') {
            if (($setup->inbound() || $setup->provider() === 'elevenlabs') && $setup->publicUrl() === null) {
                return [$setup, 422, ['confirm' => ['Configura un URL HTTPS pubblico per i webhook nell’app.']], null];
            }
            if ($setup->outbound() && (($data['policy']['urgent_callback'] ?? false) || !empty($data['policy']['digest_at']))
                && $this->configuration->recipient($tenant, 'briefing', $actor) === null) {
                return [$setup, 422, ['confirm' => ['Verifica nell’app il recapito del titolare prima di attivare i richiami automatici.']], null];
            }
            if ($setup->inbound()) {
                $did = $data['line']['did'];
                $project = $setup->provider() === 'openai_live' ? $data['provider']['project_id'] : null;
                if ($this->conflictsWithStaticIngress($did, $project)) {
                    return [$setup, 409, ['confirm' => ['Il numero o il progetto OpenAI è già configurato per l’ingresso nell’app.']], null];
                }
                $attributes = ['inbound_did' => $did, 'inbound_openai_project' => $project];
            }
            $data['owner'] = $actor;
            $data['public_url'] = $setup->publicUrl();
        }

        return [$this->advance($row, $data, $attributes), 200, [], null];
    }

    private function conflictsWithStaticIngress(string $did, ?string $project): bool
    {
        foreach (config('voice-agent.lines', []) as $line) {
            if (!($line['inbound'] ?? false)) {
                continue;
            }
            if (($line['did'] ?? $line['caller_id'] ?? null) === $did) {
                return true;
            }
            $account = $line['ingress']['account'] ?? null;
            if ($project !== null && $account !== null && ($line['ingress']['driver'] ?? null) === 'openai_live'
                && ($this->configuration->account('voice', $account)['project_id'] ?? null) === $project) {
                return true;
            }
        }

        return false;
    }

    private function finishRemote(Installation $claimed, array $result): array
    {
        $row = $this->store->locked($claimed->row->id);
        $data = $this->store->decode($row);
        if ($row->operation !== $claimed->row->operation) {
            return [new Installation($row, $data), 409];
        }

        if (isset($result['issue'])) {
            $row = $this->store->update($row, [
                'issue' => $result['issue'], 'operation' => null, 'claimed_at' => null, 'revision' => $row->revision + 1,
            ]);

            return [new Installation($row, $data), 422];
        }
        if (isset($result['agent_id'])) {
            $data['agents'][substr($row->step, 7)] = $result['agent_id'];
        }

        return [$this->advance($row, $data), 200];
    }

    private function advance(object $row, array $data, array $attributes = []): Installation
    {
        $path = $this->form->path(new Installation($row, $data));
        $index = array_search($row->step, $path, true);
        $next = $path[$index + 1] ?? null;
        $row = $this->store->update($row, $attributes + [
            'step' => $next ?? 'completed', 'data' => $this->store->encode($data),
            'revision' => $row->revision + 1, 'issue' => null, 'operation' => null, 'claimed_at' => null,
            'published_at' => $next === null ? Data::now() : null,
        ]);

        return new Installation($row, $data);
    }

    private function mayGoBack(Installation $setup): bool
    {
        $row = $setup->row;

        return $row->operation === null && $row->issue !== 'remote_result_unknown' && empty($setup->data['agents'])
            && $this->form->previous($setup) !== null;
    }

    private function response(Installation $setup, string $actor, array $errors): array
    {
        $row = $setup->row;
        $complete = $row->published_at !== null;
        $busy = $row->operation !== null;
        $path = $this->form->path($setup);
        $details = [];
        if (isset($setup->data['purpose'])) {
            $details = [
                'provider' => $setup->provider(),
                'direction' => $setup->data['purpose']['direction'],
                'callback_url' => $setup->callback(),
                'did' => $setup->data['line']['did'] ?? null,
                'profiles' => array_values(array_filter(array_map(function (string $role) use ($setup): ?array {
                    $profile = $setup->profile($role);

                    return $profile === null ? null : [
                        'id' => $role, 'name' => $profile['name'], 'language' => $profile['language'],
                        'voice' => $profile['voice'], 'provider_agent_id' => $profile['agent_id'],
                    ];
                }, $setup->roles()))),
                'external_setup' => $this->externalSetup($setup),
            ];
        }
        if (str_starts_with($row->step, 'create_')) {
            $details['provider_agent_name'] = $setup->agentName(substr($row->step, 7));
        }

        $response = [
            'schema_version' => 1,
            'id' => $row->id,
            'revision' => (int) $row->revision,
            'status' => match (true) {
                $complete => 'completed',
                $busy => 'processing',
                $row->issue !== null => 'needs_attention',
                default => 'draft',
            },
            'progress' => ['current' => $complete ? count($path) : array_search($row->step, $path, true) + 1, 'total' => count($path)],
            'step' => $complete ? null : $this->form->step($setup),
            'actions' => $complete || $busy ? [] : ['submit', ...($this->mayGoBack($setup) ? ['back'] : [])],
            'details' => (object) $details,
            'errors' => (object) $errors,
        ];
        if ($busy) {
            $response['retry_after_seconds'] = 2;
        }
        if ($row->issue !== null) {
            $response['issue'] = ['code' => $row->issue, 'message' => $this->issueMessage($row->issue)];
        }
        if ($complete) {
            $response['installation'] = [
                'line_id' => $setup->alias('line'),
                'voice_account_id' => $setup->alias('voice'),
                'profiles' => $details['profiles'],
                'outbound_enabled' => $setup->outbound() && (bool) config('voice-agent.outbound_enabled'),
                'self_recipient_verified' => $setup->outbound() && $this->configuration->recipient($row->tenant, 'self', $actor) !== null,
                'live_call_verified' => false,
            ];
        }

        return $response;
    }

    private function externalSetup(Installation $setup): array
    {
        if ($setup->provider() === 'elevenlabs') {
            return [
                ['key' => 'elevenlabs_sip', 'label' => 'Importa il DID come numero SIP e configura i trunk DIDWW nel workspace ElevenLabs.'],
                ['key' => 'elevenlabs_webhook', 'label' => 'Crea un webhook HMAC nel workspace per questo URL.', 'value' => $setup->callback()],
            ];
        }
        if (!$setup->inbound()) {
            return [];
        }

        $project = $setup->data['provider']['project_id'] ?? null;

        return [
            ['key' => 'openai_webhook', 'label' => 'Registra il webhook live.transport.incoming nel progetto OpenAI.', 'value' => $setup->callback()],
            ['key' => 'didww_route', 'label' => 'Instrada il DID verso l’URI SIP del progetto da DIDWW.',
                'value' => $project === null ? null : 'sip:'.$project.'@sip.api.openai.com;transport=tls'],
        ];
    }

    private function issueMessage(string $issue): string
    {
        return match ($issue) {
            'remote_result_unknown' => 'ElevenLabs potrebbe avere già creato l’agente. Recupera quello con il nome indicato.',
            'phone_mismatch' => 'L’ID selezionato non corrisponde al DID SIP configurato.',
            'phone_already_assigned' => 'Il DID è già assegnato a un altro agente nel workspace ElevenLabs.',
            'trunk_missing' => 'Completa la configurazione SIP in ElevenLabs per le direzioni selezionate.',
            'webhook_mismatch' => 'Controlla ID, URL, stato e autenticazione HMAC del webhook ElevenLabs.',
            'provider_permission_denied' => 'Verifica che la chiave ElevenLabs abbia accesso alle risorse e i permessi dell’operazione.',
            'provider_resource_missing' => 'La risorsa non è stata trovata nel workspace ElevenLabs.',
            'provider_rejected' => 'ElevenLabs ha rifiutato i parametri. Controlla i valori configurati e riprova.',
            default => 'L’operazione ElevenLabs non è stata confermata. Puoi riprovare il passaggio.',
        };
    }
}
