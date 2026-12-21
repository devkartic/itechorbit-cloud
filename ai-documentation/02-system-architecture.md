# System architecture

See the [architecture](diagrams/architecture.md), [data flows](diagrams/data-flow.md) and [module dependencies](diagrams/module-dependencies.md).

## Request boundaries

[bootstrap/app.php](../app/bootstrap/app.php) installs security headers and separates three entry points:

| Surface       | Boundary and handler                                                                                                                                                          |
| ------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Dashboard     | Configured Cloud host; session authentication, CSRF, verification and privileged MFA; [routes/web.php](../app/routes/web.php)                                                 |
| Private API   | Configured API host with `/v1`; stateless bearer credentials; [routes/api.php](../app/routes/api.php)                                                                         |
| Public widget | Cloud host `/widget/v1`; exact-origin CORS and short-lived widget capabilities; [app/Http/Controllers/WidgetController.php](../app/app/Http/Controllers/WidgetController.php) |

Fortify registers native authentication and account-security routes. Vue pages are delivered through Inertia; the widget is built separately as an IIFE with a closed Shadow DOM. Request-scoped `WorkspaceContext` derives the organization from the authorized route, not a global browser/session organization selection. Separate tabs therefore remain independent.

Controllers validate and authorize requests, then delegate business changes to existing domain/shared services. Not every controller is thin: generic management presentation/editor behavior is centralized in `ManagementController` and `ManagementEditorController`. Do not assume a repository or event-sourcing layer exists.

## Persistence and services

MariaDB stores identity, permissions, website ownership, contracts, knowledge text and accounting. Eloquent relationships and composite foreign keys reinforce tenant ownership. `TenantContext` scopes queued execution but is not an automatic replacement for explicitly scoped queries. Redis stores runtime coordination; Qdrant holds derived vectors and never supplies authoritative answer text. Returned vector identities are resolved against SQL before entering prompts.

[app/Providers/AppServiceProvider.php](../app/app/Providers/AppServiceProvider.php) binds infrastructure interfaces, including Ollama, Qdrant, public fetchers and the unavailable payment gateway. Private AI transport and public website transport are separate: user-supplied website URLs never become model-provider URLs.

Commercial transitions use organization/record locks and transactions. Remote inference, website fetching and vector writes occur outside long financial/tenant SQL transactions; the result is revalidated before activation or delivery.

## Jobs and scheduler

| Job                           | Responsibility                                                                 |
| ----------------------------- | ------------------------------------------------------------------------------ |
| `CrawlWebsite`                | Run bounded batches of the durable website crawl                               |
| `IndexKnowledge`              | Embed/upsert an immutable revision and promote only current authorized content |
| `VerifyWebsiteOwnership`      | Refresh website proof and claim eligibility                                    |
| `PurgeWebsiteArtifacts`       | Retry scoped vector/file cleanup after SQL deletion                            |
| `SendAccessInvitation`        | Deliver invitation mail through configured transport                           |
| `DeliverBusinessNotification` | Deliver an outbox-derived notification with retry tracking                     |

Source: [app/Jobs/](../app/app/Jobs/). Mail verification/reset notifications also use Laravel queued notifications. Business outbox processing and knowledge-job dispatch are different mechanisms; the latter is not a general transactional outbox.

| Scheduled operation                                                                         | Frequency          |
| ------------------------------------------------------------------------------------------- | ------------------ |
| Scheduler heartbeat, expired usage release, lifecycle reconciliation, website-cleanup retry | Every minute       |
| Due website synchronization                                                                 | Every five minutes |
| Due website proof checks                                                                    | Hourly             |

Source: [routes/console.php](../app/routes/console.php). Lifecycle reconciliation includes renewal invoices, trial/claim/transfer expiry, notifications and outbox delivery dispatch. Scheduled `withoutOverlapping` guards coexist with SQL locks and unique records; scheduler frequency is not the same as each plan's six-hour sync interval.

## Visitor reply queue

With `AI_VISITOR_QUEUE_ENABLED=true`, widget chat admission creates an encrypted visitor request and dispatches `AnswerVisitor` explicitly to Redis's `chat` queue. Admission waits up to three seconds for its short cache lock; the dedicated worker serializes generation. Other visitors poll their own request using the same bearer session and exact Origin. API and studio completions remain synchronous. See the [visitor queue runbook](visitor-chat-queue.md) and [queued reply sequence](diagrams/sequence-diagrams.md#queued-visitor-reply).

## Reliability boundaries

Index jobs have 210-second timeouts, a 240-second fenced lease and delayed retries. Default Redis/database queue `retry_after` is 300 seconds. The worker runs with a 240-second timeout and 250-second stop grace. Changing these independently can permit overlapping work. The dedicated visitor chat worker instead uses a 160-second timeout and 170-second stop grace; its Redis retry interval must remain longer than the worker timeout.

Notification delivery is at least once: SMTP acceptance followed by a process crash can produce another send. Payment settlement and claim transitions enforce their own idempotency. Health checks establish process/dependency readiness, not answer quality or production certification.

## Ingestion and reply budgets

Website extraction preserves useful contact text and up to 32,000 characters per page, marking excerpts. Manual text/FAQ ingestion uses an 8,000-character bound; PDFs allow 2 MiB/10 pages, reject active/encrypted content, and run extraction in a restricted CLI subprocess without inherited secrets. Scans/OCR are unsupported. Original PDFs are not retained; extracted knowledge is persisted.

Revision fingerprints bind content to model/dimensions/collection and the chunker version. Indexing batches at most eight chunks; fenced promotion follows complete upsert. Changing that identity requires a compatible new collection/reindex, rather than reusing incompatible vectors. Failed replacements retain last-good eligible content; source disable/exclusions/claim changes can still withdraw it.

Retrieval fuses bounded semantic and lexical candidates, then passes at most six deduplicated passages within a 2,400-character evidence budget to generation. Query embeddings are cached for 15 minutes under organization/assistant/model/index identity, not as cross-tenant answers. Generation defaults to 256 output tokens, a separate 64-token verification and a shared 140-second completion deadline. `chat_completions.diagnostics` records bounded timings/outcomes without prompts or page text; `ai_inference_runs` records provider measurements separately from commercial response units. See [retrieval](../app/app/AI/Rag/KnowledgeRetriever.php), [answer generation](../app/app/AI/Rag/GroundedAnswer.php) and the [ingestion protocol](../../../docs/ai-rag-architecture.md).
