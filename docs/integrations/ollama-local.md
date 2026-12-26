# Native Ollama provider

OpenGRC's **Ollama (local)** provider uses Ollama's OpenAI-compatible
`/v1/chat/completions` endpoint. It needs no API key, keeps requests on the LAN
and still passes through the DLP guard before any prompt leaves the application.

## Deployment on CT102 (`Ollama2PT`)

| Item | Value |
|---|---|
| Container | Proxmox CT 102, node `pve` (`172.16.16.95`) |
| Address | `172.16.16.33:11434` |
| Service | `ollama.service`, `OLLAMA_HOST=0.0.0.0`, Ollama v0.40.26 |
| Installed models | `qwen2.5-coder:7b`, `gemma4:latest`, `rnj-1:latest`, `gurubot/llama3-alpha-centauri-uncensored:latest` |
| OpenGRC setting | `ai.enabled=true`, `ai.provider=ollama`, `ai.ollama_url=http://172.16.16.33:11434`, `ai.ollama_model=qwen2.5-coder:7b` |

The pilot app container reaches CT102 directly on `172.16.16.33:11434`; no host
gateway or proxy is required. Change the provider, URL or model in **Admin →
Settings → AI settings**. The model field is the exact name shown by
`ollama list`.

## Verify

From the OpenGRC app container:

```bash
curl -sS http://172.16.16.33:11434/api/tags
```

Or via the application:

```bash
php artisan tinker --execute="echo app(App\Services\Ai\AiService::class)->endpoint();"
```

A chat completion is sent to
`http://172.16.16.33:11434/v1/chat/completions`. The assistant remains read-only;
Ollama only narrates the bounded facts returned by the fixed assistant
catalogue. Raw prompts, evidence payloads and personal data are not written to
the model service beyond the prompt that the DLP guard has already checked.

## Limits

- CT102 has no dedicated GPU exposed to the container it uses CPU inference; a
  7B model answers in seconds but is not a substitute for a hosted model on
  large prompts.
- The assistant's fixed catalogue and prompt-injection guards are in ADR 0046;
  changing provider does not change what the model is allowed to do.
- Ollama is reachable on the LAN; restrict `11434` at the firewall if other
  subnets should not call it.
