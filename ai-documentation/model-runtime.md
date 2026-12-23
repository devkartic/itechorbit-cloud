# Model runtime settings

Verified on 23 December 2026. Local development and production run Ollama with the same three-core CPU allowance. The application uses the following local-model configuration; no hosted inference API is involved.

| Setting | Local development | Production |
| --- | --- | --- |
| Chat model | `qwen3:1.7b` | `qwen3:1.7b` |
| Ollama CPU allowance | 3 cores | 3 cores |
| Ollama memory limit | 2 GiB | 4 GiB |
| Embedding model | `nomic-embed-text:v1.5` | Confirm separately before changing |
| Embedding dimensions | 768 | Confirm separately before changing |
| Vector collection | `itoc_nomic_v15_768_v1` | Confirm separately before changing |
| Application chat-call timeout | 90 seconds | 90 seconds |

The local application keeps the model loaded for 120 seconds after a chat call. The provider disables Qwen3 thinking, uses temperature zero and a 4096-token context, and requests structured JSON. Generation permits 256 output tokens; verification permits 64. A separate model call verifies factual support before delivery. These application settings are defined in `app/config/ai.php` and `app/app/AI/Providers/OllamaProvider.php`.

## Local persistence

`environments/development/.env` in the workspace root now sets `OLLAMA_CPUS=3.0`. `infrastructure/ai/ollama/compose.yaml` consumes this setting. The running `itoc-development-ollama-ollama-1` container was also updated to three cores without restarting it, and remained healthy. Retain the environment setting when recreating the stack.

## Production persistence and measurements

The running `itoc-production-ai-ollama-1` container was updated with `docker update --cpus 3`. This survives container restarts. The production deployment's Compose CPU setting must also be changed to three cores before recreating that container; that file was inaccessible to the deployment SSH user, so persistence across recreation has not been applied or verified.

A synthetic short services question with the model already loaded took 31.97 seconds at two cores and 23.84 seconds at three cores, with identical replies (about 25% faster). The initial cold request took 59.14 seconds, including 17.39 seconds loading the model. These are single direct model-call measurements, not end-to-end widget latency or a concurrency benchmark.

Actual production widget generation and verification previously took roughly 70 and 40 seconds respectively on one successful request. Three other model calls failed at the 90-second timeout. A three-core allowance improves available compute but does not guarantee every request finishes within the existing timeout. Requests remain serialized; queued visitors also wait for earlier work.

The production VPS has four logical CPUs. The three-core Ollama cap leaves CPU capacity for the website and other services. Memory limits were retained separately for each environment; increasing CPU did not change model, memory, timeout or factual verification behavior.
