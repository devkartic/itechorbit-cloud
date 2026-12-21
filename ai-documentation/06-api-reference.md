# API reference

Private routes use the configured API host (`api.itechorbit.local:18081` locally; intended production `api.itechorbit.com`). Dashboard cookies do not authenticate them. Send `Authorization: Bearer <server-key>`; keys are hashed, scoped, expiring, organization- and website-bound and returned once. Never embed these private keys in customer JavaScript. Existing keys keep their original scopes. Migration binds single-website legacy keys to that website; an ambiguous unbound key cannot access a multi-website organization and must be replaced. Issue keys from the selected website’s API keys module with only the scopes your integration needs. A Website A key cannot access Website B, even in the same organization.

| Method | Path                       | Scope             | Behavior                                                                             |
| ------ | -------------------------- | ----------------- | ------------------------------------------------------------------------------------ |
| GET    | `/v1`                      | public            | capability discovery; `chat_enabled` reflects configured switch, not model readiness |
| GET    | `/v1/usage`                | `usage:read`      | the key’s website subscription-period response allowance/counters and website ID     |
| GET    | `/v1/models`               | `chat:write`      | stable `itech-chatbot` alias when AI is configured, otherwise an empty list          |
| POST   | `/v1/chat/completions`     | `chat:write`      | grounded non-streaming completion with quota reservation and idempotency             |
| POST   | `/v1/knowledge/sources`    | `knowledge:write` | create an organization/AI Assistant-owned manual text or FAQ source                  |
| POST   | `/v1/knowledge/sync`       | `knowledge:write` | snapshot/enqueue indexing; 202 pending, 200 if unchanged and already ready           |
| GET    | `/v1/knowledge/syncs/{id}` | `knowledge:read`  | tenant-scoped safe status, failure code and chunk count                              |

## Completion request

Send `Content-Type: application/json` and an `Idempotency-Key` header of 8–128 ASCII letters/digits/underscore/dot/colon/hyphen. Use a fresh UUID per new request and the same value/body to retry that request.

```json
{
    "model": "itech-chatbot",
    "chatbot_id": "YOUR_INTERNAL_CHATBOT_ULID",
    "messages": [{ "role": "user", "content": "What are your support hours?" }],
    "stream": false
}
```

Only one user message is supported initially, up to 2,000 Unicode characters. `stream` may be omitted or false. System/assistant history, streaming, tools/functions, images/audio, temperature, provider selection and arbitrary extra parameters are rejected. Each request is answered independently; private API requests do not supply prior dialogue. Widget requests can include up to three recent completed turns from the same session when the subscription enables conversation history. Private API requests may test draft AI Assistants; public widget sessions require published state and verified origin. Use the internal AI Assistant ID here, and its separate `public_id` in embeds.

Successful responses follow the practical OpenAI shape:

```json
{
    "id": "chatcmpl-COMPLETION_ULID",
    "object": "chat.completion",
    "created": 1793260800,
    "model": "itech-chatbot",
    "choices": [
        {
            "index": 0,
            "message": {
                "role": "assistant",
                "content": "Our team provides support on weekdays. [1]"
            },
            "finish_reason": "stop"
        }
    ],
    "itechorbit": {
        "evidence": true,
        "sources": [
            {
                "source_id": "SOURCE_ULID",
                "chunk_id": "CHUNK_ULID",
                "title": "Support",
                "url": "https://www.example.com/support",
                "visibility": "organization"
            }
        ],
        "response_units": 1,
        "answer_mode": "grounded-conversational"
    }
}
```

Website source URLs point to the original canonical HTTPS page on the assistant’s verified website. Replies explain synchronized website text first, with references supplied separately. A reference without an eligible public URL contains its title only. References are checked against the current organization, assistant, enabled source and active revision; stored or model-generated URLs are never trusted. API source order and chunk citation numbering remain intact; browser interfaces combine duplicate page links and open them in a new tab. Private indexed snapshots remain available through Manage knowledge. Older completed requests and conversation history project eligible public URLs when read, without rewriting stored responses or charging additional response units. Answers use natural wording on behalf of the website owner, with per-sentence citations, literal-detail validation and a separate grounding check. If knowledge/citations are insufficient or model output cannot be grounded, a clear support fallback is returned with `evidence=false` and empty sources. An unsupported fallback consumes zero response units. Provider/network failures emit no answer and release the reservation. Response units are separate from model token usage.

Request fingerprints bind organization/current period, AI Assistant, public model alias and question; widget fingerprints additionally bind the session. A completed retry returns the persisted result without another generation/charge, after rechecking source availability. Payload reuse conflicts return 409. Pending/failed request IDs return 409; use a new ID after a terminal failure. Responses/questions are encrypted at rest with the independent Cloud APP_KEY. Retain that key with encrypted backups. Replay data is retained even if history display is disabled; a retention/privacy policy remains a production gate.

Authentication errors use 401/403; foreign tenant resources return 404. Validation is 422, idempotency/evidence changes 409, rate/quota/capacity exhaustion 429 and safe provider/configuration failures 503. Completion responses have `X-Request-ID`; 429 responses have Retry-After. Key/organization/IP buckets apply before generation; a single CPU generation lock and one pending request per organization bound initial capacity. The generic validation envelope on non-completion routes follows Laravel's JSON errors. Do not rely on HTTP 200 as proof that an answer had evidence: inspect `itechorbit.evidence`.

## Knowledge requests

Text source: `{"chatbot_id":"...","title":"Support","kind":"text","body":"..."}`. FAQ source: `{"chatbot_id":"...","title":"Returns","kind":"faq","question":"How do returns work?","answer":"..."}`. Text is limited to 8,000 characters; FAQ question/answer to 500/7,000. Source creation does not fetch websites or automatically index content. Sync uses `{"chatbot_id":"...","source_id":"..."}` and requires an asynchronous queue plus configured AI/index. Sync IDs are immutable revision IDs; states include pending, indexing, ready, failed and obsolete. Errors are safe codes, never provider bodies or source text. PDF uploads, website ownership/crawls, source edits/disable and publishing are currently authenticated dashboard operations.

## Widget

```html
<script
    src="https://cloud.itechorbit.com/widget/v1/assistant.js"
    data-assistant-id="PUBLIC_ASSISTANT_ID"
    defer
></script>
```

The standalone TypeScript-built IIFE uses a Shadow DOM, escaped text, responsive layout, branding/welcome text, loading/errors, citations and human-support fallback. Its script URL must be HTTPS when embedded on an HTTPS site. The optional gateway TLS overlay is prepared; real certificates, DNS and trusted TLS termination require the production ingress setup. Do not try to embed local HTTP assets into an HTTPS website.

POST `/widget/v1/sessions` on the Cloud host uses `{"chatbot_id":"PUBLIC_ID"}` and the browser's exact Origin. It mints a random 256-bit hashed, 30-minute token for one published AI Assistant/origin/session. POST `/widget/v1/chat` uses that token as Bearer, `Idempotency-Key`, Origin and `{"message":"..."}`. Tokens stay in widget memory and are never private management keys; cookies are omitted. Reloading creates a new session. Answers use the same quotas and grounding as private completions. Public output omits organization IDs and private dashboard URLs; website sources may link only to their validated same-origin canonical HTTPS pages, and public replies do not include manual/PDF evidence under the current website-only answer policy.

CORS permits exact currently verified origins only, never wildcard credential access. Session minting, IP/session/organization calls and subscription quotas are bounded. Unpublishing, subscription cancellation, proof expiry/removal or token expiry prevent further generation. Origin is not authentication for a non-browser attacker; unguessable scoped capabilities, rate limits, quotas and CPU bounds limit abuse. Website owners must not put sensitive internal knowledge into a publicly published AI Assistant. No CAPTCHA or external abuse provider is enabled by default; assess public-traffic abuse before launch.

## Session-authenticated application endpoints

These are dashboard routes, **not private bearer API endpoints**. Use the configured dashboard host, session cookies and CSRF protection for writes. Verification, MFA and controller/policy checks apply; sensitive administration also requires recent password confirmation. Browser mutations usually redirect with flash/errors rather than return a stable public JSON contract.

| Method/path                                                               | Purpose / key inputs                                                                                            |
| ------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| `GET /organizations/{organization}/billing`                               | Authorized website billing workspace                                                                            |
| `GET /organizations/{organization}/billing/preview`                       | JSON quote; `subscription_id`, `plan_id`, `billing_interval=monthly                                             | yearly` |
| `POST /organizations/{organization}/billing/purchases`                    | Initial/renewal/reactivation/change request; website, plan, interval, idempotency and quote fields as validated |
| `POST /organizations/{organization}/billing/purchases/{purchase}/payment` | Submit evidence/reference; does not prove settlement                                                            |
| `POST /organizations/{organization}/billing/plan-change`                  | Schedule next-period plan/interval                                                                              |
| `POST /organizations/{organization}/billing/preferences`                  | `subscription_id`, `action=cancel                                                                               | resume  | cancel_change` |
| `GET /organizations/{organization}/billing/invoices/{invoice}`            | Scoped JSON when requested, otherwise printable Inertia invoice                                                 |
| `POST /administration/commerce/purchases/{purchase}/review`               | Authorized trusted payment review; decision, reason and exact verified transaction fields                       |
| `POST /administration/commerce/chatbots/{chatbot}/approve`                | Separate assistant approval with reason; does not settle payment or publish                                     |
| `POST /organizations/{organization}/chatbots/{chatbot}/preview`           | Private Studio completion with membership/use/knowledge checks                                                  |
| `POST /organizations/{organization}/chatbots/{chatbot}/crawl`             | Queue guarded website synchronization                                                                           |
| `PATCH /organizations/{organization}/chatbots/{chatbot}/publishing`       | Publish/unpublish with readiness and current ownership checks                                                   |

For precise form payloads, inspect [FormRequests](../app/app/Http/Requests/), [web routes](../app/routes/web.php), [BillingController](../app/app/Http/Controllers/BillingController.php), [CommerceController](../app/app/Http/Controllers/CommerceController.php) and [Studio controller](../app/app/Http/Controllers/ChatbotStudioController.php). Money forms use decimal currency amounts; supported legacy `*_minor` fields retain their existing semantics and mixed formats are rejected. There is no public payment webhook route.

## Implementation references

[Host/middleware registration](../app/bootstrap/app.php), [API routes](../app/routes/api.php), [API-key middleware](../app/app/Http/Middleware/AuthenticateApiKey.php), [completion controller](../app/app/Http/Controllers/ChatCompletionController.php), [knowledge controller](../app/app/Http/Controllers/KnowledgeApiController.php), [widget controller](../app/app/Http/Controllers/WidgetController.php), [reservation/replay service](../app/app/AI/Rag/CompletionService.php).


## Queued widget replies

When `AI_VISITOR_QUEUE_ENABLED=true`, `POST /widget/v1/chat` returns HTTP 202 with `request_id` and a request status instead of an immediate answer. Submit `POST /widget/v1/chat/status` with `{"request_id":"ULID"}`, the same Bearer token, exact Origin and JSON content type. Pending replies return HTTP 202 (`queued` or `processing`); completed replies return HTTP 200 with `message`, `evidence` and `sources`. The completion response is identified by its answer fields; it does not need a `status: completed` field. Failed/expired requests return HTTP 409 `request_failed`. A session cannot poll another visitor's request.

Admission can return HTTP 429 `queue_busy` for lock contention or `queue_full` for outstanding-request limits, and HTTP 503 `queue_unavailable` if dispatch fails. Reuse the same idempotency key when retrying a submission after a lost network response. Use a new key after a terminal failure. With the queue feature disabled, successful chat responses remain synchronous HTTP 200. Both `assistant_id` and the legacy `chatbot_id` session field are supported, with exactly one supplied.

See [visitor chat operations and browser recovery](visitor-chat-queue.md) for limits, timeouts and verification evidence.
