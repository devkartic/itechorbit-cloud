# Visitor chat on a small VPS

The website widget supports an asynchronous Redis `chat` queue. Keep one `chat-worker` replica and Ollama parallelism at one on a 4-core, 8 GB CPU VPS. Existing API and studio clients retain their synchronous contract.

## Deployment

1. Build updated PHP and web images, including the widget assets.
2. Run `php artisan migrate --force` with the updated PHP image.
3. Start `chat-worker` from `docker/worker.compose.yaml` using the same PHP image, environment and Redis as the app. Keep the regular worker and scheduler running.
4. Set `AI_VISITOR_QUEUE_ENABLED=true` for the web PHP runtime and deploy it. Keep it disabled until the migration and worker are ready.
5. Verify five independent sessions and monitor queue age, worker health, CPU, RAM, failure rate and response latency. This feature does not promise five simultaneous generations.

Admission allows five outstanding requests per organization, one per visitor session, and ten globally (configurable with `AI_VISITOR_QUEUE_LIMIT`). Queued work waits up to 240 seconds; running generation has the existing 140-second overall deadline and a 160-second worker timeout. Redis retry_after must exceed the worker timeout (existing default: 300 seconds). Expired work fails without starting inference. Heavy indexing still shares Ollama: schedule website synchronization outside peak chat hours.

Visitor jobs explicitly use the Redis `chat` queue regardless of the default application queue connection. Admission waits up to three seconds for brief contention before returning `queue_busy`; it does not run generation in the HTTP request. Worker failures log only the request ID and error code or exception class, never visitor text or provider error details.

Widget submission returns 202 with a request ID. POST `/widget/v1/chat/status` uses the same bearer token and exact Origin and only exposes that session's request. The widget polls every three seconds and shows “Typing…” while waiting for the response. Queue payloads contain only opaque IDs. Questions and results are encrypted in SQL; temporary request records are purged hourly after one hour. Repeating a submission key reuses the request; conflicting content is rejected.

When conversation history is included in the plan, at most three recent completed turns from the same organization/chatbot/widget session and last 30 minutes are supplied as untrusted context. Website passages remain the only factual evidence. Reset clears the widget session so subsequent messages cannot reuse its history. Session expiry also ends context; this is not cross-device identity tracking.

## Optional FAQ cache

Set `AI_PUBLIC_FAQ_QUESTIONS` to an explicit `|`-separated list of public, standalone FAQ questions. Default: empty, so shared answer caching is off. Only exact case-insensitive matches with no conversation history qualify. Keys include the actual model, question, authorized evidence IDs and text, and prompt version. TTL is 15 minutes. Changed retrieved knowledge produces a different key; existing evidence and subscription checks remain in force. Cached supported replies count as one response unit for each visitor; idempotent replays do not count twice. Embedding caching remains enabled independently.

One serialized worker coalesces the expensive generation for identical allowlisted first questions through the FAQ cache. Retrieval still runs per visitor. Personalized and follow-up answers never use this shared cache. Repeated questions outside the allowlist are generated independently.

## Verification and limitations

Run the isolated MariaDB integration suite and frontend typecheck/build before deployment. Test queue limits, session isolation, expiry, idempotency, quota settlement, publication revocation, FAQ reuse and follow-up history. A timed-out queued request gets a neutral retry message; no billing state is exposed publicly. Load-test uncached questions on the target VPS before raising concurrency. Studio/API requests can temporarily occupy the global inference lock; queued widget jobs back off within their deadline.
