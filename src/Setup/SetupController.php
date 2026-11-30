<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Contracts\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final readonly class SetupController
{
    public function __construct(private TenantResolver $scope, private SetupStore $store, private SetupWizard $wizard) {}

    public function __invoke(Request $request): JsonResponse
    {
        $actor = $this->scope->actor();
        abort_unless($actor !== null, 401);
        $tenant = $this->scope->tenant();
        Gate::authorize('voice-agent.manage-setup', $tenant);

        if (!$this->store->installed()) {
            return $this->response(['message' => 'Esegui le migrazioni del pacchetto Voice Agent.'], 503);
        }
        if (strlen($request->getContent()) > 64 * 1024) {
            return $this->response(['message' => 'Richiesta di configurazione troppo grande.'], 413);
        }
        if (!$request->isJson()) {
            return $this->response(['message' => 'Invia i dati del wizard come application/json.'], 415);
        }

        $body = json_decode($request->getContent());
        if (!is_object($body)) {
            return $this->response(['message' => 'Invia un oggetto JSON.'], 400);
        }

        $input = json_decode($request->getContent(), true);
        $action = $input['action'] ?? 'resume';
        $change = in_array($action, ['submit', 'back'], true);
        $validator = Validator::make($input, [
            'action' => ['sometimes', 'required', 'string', 'in:resume,submit,back'],
            'id' => [$change ? 'required' : 'sometimes', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'revision' => [$change ? 'required' : 'sometimes', 'integer', 'min:0'],
            'step' => [$change ? 'required' : 'sometimes', 'string', 'max:48'],
            'values' => ['sometimes', 'array'],
        ]);
        if ($validator->fails() || (isset($body->values) && !is_object($body->values))) {
            return $this->response([
                'message' => 'Richiesta del wizard non valida.',
                'errors' => (object) ($validator->errors()->toArray() + (isset($body->values) && !is_object($body->values)
                    ? ['values' => ['Invia un oggetto come valori del passaggio.']] : [])),
            ], 422);
        }

        [$data, $code] = $this->wizard->exchange($tenant, $actor, $validator->validated());

        return $this->response($data, $code);
    }

    private function response(array $data, int $status): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }
}
