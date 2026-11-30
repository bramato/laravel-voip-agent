<?php

namespace Bramato\VoiceAgent\Setup;

use Illuminate\Support\Facades\Validator;

final class SetupForm
{
    private const LOCAL = ['purpose', 'line', 'provider', 'receptionist', 'owner_briefing', 'policy', 'review'];

    public function path(Installation $setup): array
    {
        $path = ['purpose', 'line', 'provider', ...$setup->roles()];
        if ($setup->outbound()) {
            $path[] = 'policy';
        }
        $path[] = 'review';

        if ($setup->provider() === 'elevenlabs') {
            $path[] = 'verify_elevenlabs';
            foreach ($setup->roles() as $role) {
                $path[] = 'create_'.$role;
            }
            if ($setup->inbound()) {
                $path[] = 'connect_line';
            }
        }

        return $path;
    }

    public function local(string $step): bool
    {
        return in_array($step, self::LOCAL, true);
    }

    public function previous(Installation $setup): ?string
    {
        $index = array_search($setup->row->step, $this->path($setup), true);

        return $index > 0 ? $this->path($setup)[$index - 1] : null;
    }

    public function step(Installation $setup): array
    {
        $key = $setup->row->step;
        [$title, $description, $submit, $fields] = match ($key) {
            'purpose' => ['Configura la voce', 'Scegli il provider e le direzioni di chiamata da abilitare.', 'Continua', $this->purpose()],
            'line' => ['Linea DIDWW', 'Inserisci un numero DIDWW già disponibile e i parametri del trunk per le direzioni selezionate.', 'Continua', $this->line($setup)],
            'provider' => ['Account vocale', 'Collega il progetto o workspace che gestirà la voce.', 'Continua', $this->provider($setup)],
            'receptionist' => ['Agente per le chiamate in ingresso', 'Configura come risponde la segreteria.', 'Continua', $this->profile($setup, $key)],
            'owner_briefing' => ['Agente per le chiamate in uscita', 'Usa un saluto generico da riprodurre anche se risponde una segreteria.', 'Continua', $this->profile($setup, $key)],
            'policy' => ['Regole delle chiamate', 'Imposta orari, quote e richiami per questo tenant.', 'Continua', $this->policy()],
            'review' => ['Riepilogo configurazione', 'Controlla i profili, il numero e i passaggi da effettuare sul provider.', 'Conferma configurazione', $this->confirmation()],
            'verify_elevenlabs' => ['Verifica ElevenLabs', 'Controlla che il numero SIP e il webhook appartengano al workspace configurato.', 'Verifica', []],
            'create_receptionist', 'create_owner_briefing' => $this->createStep($setup),
            'connect_line' => ['Collega il numero in ingresso', 'Assegna il numero SIP alla segreteria appena creata. Se la linea ha già un altro agente, il wizard mantiene la sua assegnazione.', 'Collega il numero', $this->confirmation()],
        };

        $saved = $setup->data[$key] ?? [];
        foreach ($fields as &$field) {
            $name = $field['key'];
            unset($field['rules']);
            if (($field['write_only'] ?? false)) {
                $field['configured'] = isset($saved[$name]);
            } elseif (array_key_exists($name, $saved)) {
                $field['value'] = $saved[$name];
            }
        }

        return ['key' => $key, 'title' => $title, 'description' => $description, 'submit_label' => $submit, 'fields' => $fields];
    }

    public function validate(Installation $setup, array $values): array
    {
        $key = $setup->row->step;
        $fields = match ($key) {
            'purpose' => $this->purpose(),
            'line' => $this->line($setup),
            'provider' => $this->provider($setup),
            'receptionist', 'owner_briefing' => $this->profile($setup, $key),
            'policy' => $this->policy(),
            'verify_elevenlabs' => [],
            'create_receptionist', 'create_owner_briefing' => $this->createStep($setup)[3],
            default => $this->confirmation(),
        };

        $input = [];
        $rules = [];
        $labels = [];
        foreach ($fields as $field) {
            $name = $field['key'];
            $labels[$name] = $field['label'];
            $rules[$name] = $field['rules'];
            if (array_key_exists($name, $values)) {
                $input[$name] = $values[$name];
            } elseif (array_key_exists('default', $field)) {
                $input[$name] = $field['default'];
            }
            if (($field['write_only'] ?? false) && blank($input[$name] ?? null) && isset($setup->data[$key][$name])) {
                $input[$name] = $setup->data[$key][$name];
            }
        }
        $validator = Validator::make($input, $rules, [], $labels);
        $errors = $validator->errors()->toArray();
        foreach (array_diff_key($values, $rules) as $name => $ignored) {
            $errors[$name] = ['Il campo non appartiene a questo passaggio.'];
        }
        if ($errors !== []) {
            return [[], $errors];
        }

        foreach ($fields as $field) {
            $name = $field['key'];
            if (isset($input[$name]) && $field['type'] === 'integer') {
                $input[$name] = (int) $input[$name];
            }
            if (isset($input[$name]) && $field['type'] === 'boolean') {
                $input[$name] = (bool) $input[$name];
            }
        }

        return [$input, []];
    }

    private function purpose(): array
    {
        return [
            $this->select('provider', 'Provider vocale', ['openai_live' => 'OpenAI GPT-Live', 'elevenlabs' => 'ElevenLabs'], 'openai_live'),
            $this->select('direction', 'Direzione delle chiamate', [
                'both' => 'Ingresso e uscita', 'inbound' => 'Solo ingresso', 'outbound' => 'Solo uscita',
            ], 'both'),
        ];
    }

    private function line(Installation $setup): array
    {
        $phone = 'regex:/^\+[1-9][0-9]{6,14}$/D';
        $fields = [$this->field('did', 'Numero DID in formato E.164', 'phone', ['required', 'string', $phone])];
        if ($setup->inbound()) {
            $fields[] = $this->field('inbound_cdr_trunk', 'Nome trunk nei CDR in ingresso', 'text', ['nullable', 'string', 'max:128']);
        }
        if ($setup->outbound()) {
            array_push(
                $fields,
                $this->field('caller_id', 'Caller ID autorizzato (se diverso dal DID)', 'phone', ['nullable', 'string', $phone]),
                $this->field('outbound_cdr_trunk', 'Nome trunk nei CDR in uscita', 'text', ['nullable', 'string', 'max:128']),
                $this->field('third_party', 'Consenti contatti esterni autorizzati dall’app', 'boolean', ['required', 'boolean'], ['default' => false]),
            );
        }
        if ($setup->outbound() && $setup->provider() === 'openai_live') {
            array_push(
                $fields,
                $this->field('sip_url', 'Endpoint TLS del trunk SIP', 'text', [
                    'required', 'string', 'max:255', 'regex:/^sips:(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?(?:;transport=tcp)?$/iD',
                ], ['placeholder' => 'sips:trunk.example.com:5061']),
                $this->field('sip_username', 'Username SIP', 'text', ['required', 'string', 'max:256', 'not_regex:/[\x00\r\n]/'], ['write_only' => true]),
                $this->secret('sip_password', 'Password SIP'),
            );
        }

        return $fields;
    }

    private function provider(Installation $setup): array
    {
        $fields = [$this->secret('api_key', 'Chiave API')];
        if ($setup->provider() === 'elevenlabs') {
            array_push(
                $fields,
                $this->identifier('phone_id', 'ID del numero SIP importato in ElevenLabs'),
                $this->identifier('webhook_id', 'ID del webhook post-chiamata nel workspace'),
                $this->secret('webhook_secret', 'Segreto HMAC del webhook'),
            );

            return $fields;
        }

        array_push(
            $fields,
            $this->field('project_id', 'ID progetto OpenAI', 'text', ['required', 'string', 'regex:/^proj_[a-z0-9_-]{1,120}$/iD']),
            $this->model('model', 'Modello vocale Live', 'gpt-live-1.1'),
            $this->model('delegation_model', 'Modello delegato per i tool', 'gpt-5-mini'),
        );
        if ($setup->inbound()) {
            $fields[] = $this->field('webhook_secret', 'Segreto di firma del webhook OpenAI', 'password', [
                'required', 'string', 'max:2048', 'regex:/^whsec_[A-Za-z0-9+\/=]+$/D',
            ]);
        }

        return $fields;
    }

    private function profile(Installation $setup, string $role): array
    {
        $eleven = $setup->provider() === 'elevenlabs';
        $defaultName = $role === 'receptionist' ? 'Segreteria' : 'Assistente per i richiami';
        $instruction = preg_replace('/^Parla in italiano\. /u', '', config("voice-agent.profiles.$role.instructions", ''));
        if ($role === 'receptionist') {
            $instruction = str_replace(' Se la linea è condivisa, chiedi prima l’interno.', '', $instruction);
        }
        $fields = [
            $this->field('name', 'Nome dell’agente', 'text', ['required', 'string', 'max:60'], ['default' => $defaultName]),
            $this->field('language', 'Lingua', 'text', ['required', 'string', 'regex:/^[a-z]{2}(?:-[a-zA-Z]{2})?$/D'], ['default' => 'it']),
            $this->field('voice', $eleven ? 'ID voce ElevenLabs' : 'Voce OpenAI', 'text', ['required', 'string', 'regex:/^[a-z0-9_-]{1,128}$/iD'],
                ['default' => $eleven ? 'JBFqnCBsd6RMkjVDRZzb' : 'marin']),
            $this->field('instructions', 'Istruzioni di conversazione', 'textarea', ['required', 'string', 'max:12000'], ['default' => $instruction]),
            $this->field('first_message', 'Saluto iniziale', 'textarea', ['required', 'string', 'max:500'], ['default' => $role === 'receptionist'
                ? 'Buongiorno, sono l’assistente virtuale. Come posso aiutarla?'
                : 'Buongiorno, sono l’assistente virtuale. La contatto per un aggiornamento.']),
            $this->field('max_duration_seconds', 'Durata massima (secondi)', 'integer', ['required', 'integer', 'min:30', 'max:1800'], ['default' => 180, 'min' => 30, 'max' => 1800]),
        ];
        if ($eleven) {
            $fields[] = $this->model('conversation_model', 'Modello di conversazione', 'gpt-5-mini');
            $fields[] = $this->select('tts_model', 'Modello di sintesi vocale', [
                'eleven_v4_turbo' => 'Eleven v4 Turbo', 'eleven_flash_v2_5' => 'Eleven Flash v2.5',
                'eleven_multilingual_v2' => 'Eleven Multilingual v2',
            ], 'eleven_v4_turbo');
        }

        return $fields;
    }

    private function policy(): array
    {
        $policy = config('voice-agent.policy');
        $time = 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';

        return [
            $this->field('timezone', 'Fuso orario IANA', 'text', ['required', 'timezone'], ['default' => $policy['timezone']]),
            $this->field('start', 'Inizio fascia oraria', 'time', ['required', $time], ['default' => $policy['start']]),
            $this->field('end', 'Fine fascia oraria', 'time', ['required', $time, 'different:start'], ['default' => $policy['end']]),
            $this->field('daily_limit', 'Tentativi massimi al giorno', 'integer', ['required', 'integer', 'min:1', 'max:1000'], [
                'default' => $policy['daily_limit'], 'min' => 1, 'max' => 1000,
            ]),
            $this->field('concurrent_limit', 'Chiamate contemporanee', 'integer', ['required', 'integer', 'min:1', 'max:100'], [
                'default' => $policy['concurrent_limit'], 'min' => 1, 'max' => 100,
            ]),
            $this->field('urgent_callback', 'Richiama per messaggi urgenti', 'boolean', ['required', 'boolean'], ['default' => false]),
            $this->field('digest_at', 'Orario riepilogo giornaliero (facoltativo)', 'time', ['nullable', $time]),
        ];
    }

    private function createStep(Installation $setup): array
    {
        if ($setup->row->issue === 'remote_result_unknown') {
            return ['Recupera l’agente ElevenLabs', 'Cerca nel workspace il nome mostrato nei dettagli e inserisci l’ID di quell’agente.', 'Verifica agente', [
                $this->identifier('agent_id', 'ID agente creato nel workspace'),
            ]];
        }

        return ['Crea l’agente ElevenLabs', 'Crea il profilo nel workspace e collega i tool Laravel.', 'Crea agente', $this->confirmation()];
    }

    private function select(string $key, string $label, array $options, string $default): array
    {
        return $this->field($key, $label, 'select', ['required', 'string', 'in:'.implode(',', array_keys($options))], [
            'options' => array_map(fn ($value, $name) => ['value' => $value, 'label' => $name], array_keys($options), $options),
            'default' => $default,
        ]);
    }

    private function confirmation(): array
    {
        return [$this->field('confirm', 'Confermo', 'boolean', ['required', 'accepted'])];
    }

    private function identifier(string $key, string $label): array
    {
        return $this->field($key, $label, 'text', ['required', 'string', 'regex:/^[a-z0-9_-]{1,128}$/iD']);
    }

    private function secret(string $key, string $label): array
    {
        return $this->field($key, $label, 'password', ['required', 'string', 'max:4096', 'not_regex:/[\x00\r\n]/']);
    }

    private function model(string $key, string $label, string $default): array
    {
        return $this->field($key, $label, 'text', ['required', 'string', 'regex:/^[a-z0-9._:-]{1,128}$/iD'], ['default' => $default]);
    }

    private function field(string $key, string $label, string $type, array $rules, array $ui = []): array
    {
        return compact('key', 'label', 'type', 'rules') + ['required' => in_array('required', $rules, true)] + $ui
            + ['write_only' => $type === 'password'];
    }
}
