# Wizard API per la configurazione della voce

L’app usa un solo endpoint, `POST /api/voice-agent/setup` (route `voice-agent.setup`). La risposta indica il passo corrente, i campi per disegnare il modulo e le azioni disponibili. Il pacchetto salva una configurazione per tenant. La configurazione incompleta rimane in bozza. A completamento, linea, account e profili vengono letti dagli stessi servizi che gestiscono chiamate, webhook e worker.

## Collegare Nora

1. Installa il pacchetto e pubblica configurazione e migrazioni come indicato nel [README](../README.md#install). Pubblica anche la migrazione del wizard e applicala con `php artisan migrate`.
2. Risolvi il tenant con un binding di `Bramato\VoiceAgent\Contracts\TenantResolver`. In Nora usa l’ID del team corrente dell’utente autenticato verificando l’appartenenza. Mantieni i controlli dell’app anche in `mayDial()`.
3. Definisci l’abilità `voice-agent.manage-setup` per il titolare del team. Il pacchetto passa al gate l’ID del tenant risolto dal server.

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

Gate::define('voice-agent.manage-setup', function (User $user, string $tenant): bool {
    $team = $user->currentTeam;

    return $team !== null && (string) $team->getKey() === $tenant && $user->ownsTeam($team);
});
```

Per una vista nello stesso dominio usa i middleware predefiniti `web` e `auth` e invia il token CSRF. L’app può aggiungere `verified` in `voice-agent.setup.middleware` oppure usare il proprio middleware di autenticazione API. Imposta `VOICE_AGENT_PUBLIC_URL` sul dominio HTTPS pubblico che riceve i webhook. Il wizard usa `APP_URL` come fallback. In locale mantieni `APP_URL` allineato alla configurazione Herd di Nora e usa un indirizzo pubblico separato per i provider.

## Richiedere e inviare un passo

Invia `Content-Type: application/json` e `Accept: application/json`. Un oggetto vuoto o `{"action":"resume"}` avvia il wizard o restituisce lo stato esistente per il team corrente.

```json
{
  "schema_version": 1,
  "id": "01KB9S1KW3C00NCEZB2FVYMKT0",
  "revision": 0,
  "status": "draft",
  "progress": { "current": 1, "total": 4 },
  "step": {
    "key": "purpose",
    "title": "Configura la voce",
    "description": "Scegli il provider e le direzioni di chiamata da abilitare.",
    "submit_label": "Continua",
    "fields": [
      {
        "key": "provider",
        "label": "Provider vocale",
        "type": "select",
        "required": true,
        "write_only": false,
        "default": "openai_live",
        "options": [
          { "value": "openai_live", "label": "OpenAI GPT-Live" },
          { "value": "elevenlabs", "label": "ElevenLabs" }
        ]
      }
    ]
  },
  "actions": ["submit"],
  "details": {},
  "errors": {}
}
```

La risposta iniziale include anche il campo `direction`. Il totale può cambiare dopo la selezione del provider e delle direzioni. I tipi di campo sono `select`, `text`, `textarea`, `password`, `phone`, `time`, `boolean` e `integer`. Usa il `value` restituito dal server se presente, altrimenti il `default`. Per `write_only: true`, `configured: true` indica che un valore è già salvato. Lasciando il campo vuoto durante una modifica mantieni il valore esistente. Conserva gli input sensibili soltanto nella memoria del modulo ed escludili da log, analytics e browser storage.

Invia `id`, `revision` e `step.key` della risposta corrente con i valori del modulo.

```json
{
  "action": "submit",
  "id": "01KB9S1KW3C00NCEZB2FVYMKT0",
  "revision": 0,
  "step": "purpose",
  "values": { "provider": "elevenlabs", "direction": "both" }
}
```

Usa `action: back` con gli stessi identificatori per tornare al passo precedente quando è offerto in `actions`. Per una verifica senza campi puoi omettere `values` oppure mandare `{}`. Usa booleani JSON per le conferme e gli interruttori.

| Risposta | Comportamento del client |
| --- | --- |
| `200 draft` | Mostra il nuovo passo e le indicazioni in `details.external_setup`. |
| `200 completed` | Mostra il riepilogo. La proprietà `installation` contiene l’ID linea, l’ID account e gli ID dei profili da associare all’app. |
| `202 processing` | Attendi `retry_after_seconds` e riprendi con `action: resume`. |
| `409` | Aggiorna il modulo con lo stato restituito. Mostra `errors._step` o l’errore sul passo corrente. |
| `422` | Mostra `errors` per campo e l’eventuale `issue` del provider. In un recupero ElevenLabs usa i nuovi campi restituiti sotto `step.fields`. |
| `401`, `403` o `503` | Gestisci sessione, permessi o migrazioni richieste dalla risposta. |

## Cosa succede per ciascun provider

**OpenAI GPT‑Live.** Il wizard salva i profili locali per le sessioni Live. Per l’ingresso usa un progetto OpenAI dedicato a questa linea. Nel passo account mostra l’URL del webhook. Dopo aver ricevuto l’ID progetto, mostra l’URI SIP da impostare in DIDWW. Per l’uscita raccoglie l’endpoint TLS e le credenziali SIP. [Guida OpenAI SIP](https://developers.openai.com/api/docs/guides/voice-sip?api=live)

**ElevenLabs.** Parti da un DID già importato come numero SIP, con i trunk configurati. Crea nel workspace un webhook HMAC usando l’URL indicato nel wizard. Il wizard verifica il numero, il trunk e l’URL del webhook, crea gli agenti richiesti con i tool Laravel e, se è previsto l’ingresso, associa la segreteria al numero. Un DID già assegnato richiede un numero di prova libero o una migrazione della linea gestita dal suo amministratore. In caso di timeout durante la creazione il wizard mostra il nome univoco dell’agente da cercare nel workspace e chiede il relativo ID. La chiave deve permettere la lettura delle risorse e le modifiche esplicitamente confermate dal wizard. [Creazione agente](https://elevenlabs.io/docs/api-reference/agents/create) · [Webhook post-chiamata](https://elevenlabs.io/docs/eleven-agents/workflows/post-call-webhooks)

## Passare alle chiamate

Mantieni i recapiti verificati nell’app e restituiscili tramite `VoiceConfigurationResolver::recipient()`. Le richieste restano soggette alle policy esistenti, anche quando il wizard abilita i contatti esterni. Per attivare il dispatch, abilita `VOICE_AGENT_OUTBOUND_ENABLED=true` e avvia i worker descritti nella [guida operativa](operations.md). Usa gli ID profilo restituiti da `installation.profiles` con `VoiceAgent::requestSelfCall()` e `requestContactCall()`. Il profilo `owner_briefing` è usato da `requestOwnerBriefing()`.

`completed` certifica la pubblicazione della configurazione. Il collaudo con un numero autorizzato verifica la raggiungibilità del webhook, la firma, il routing SIP, il caller ID e l’audio. Le configurazioni statiche dell’app rimangono disponibili per i tenant privi di una configurazione pubblicata tramite wizard.
