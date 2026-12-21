# Important operation sequences

## Registration and verified organization creation

Sources: [Fortify provider](../../app/app/Providers/FortifyServiceProvider.php), [registration action](../../app/app/Actions/Fortify/CreateNewUser.php), [onboarding](../../app/app/Domain/Organizations/Onboarding.php).

```mermaid
sequenceDiagram
  actor User
  participant Web as Laravel and Fortify
  participant DB as MariaDB
  participant Queue as Queue and configured mail
  User->>Web: Register name email password
  Web->>DB: Create unverified user
  Web->>Queue: Queue verification notification
  Queue-->>User: Signed verification link
  User->>Web: Follow valid link
  Web->>DB: Mark verified and promote legacy drafts
  User->>Web: Create organization
  Web->>Web: Require active verified account and unique owner name
  Web->>DB: Transaction creates organization and owner membership
  Web-->>User: Authorized organization workspace
```

## Manual payment and activation

Sources: [purchase service](../../app/app/Domain/Purchases/Purchases.php), [billing](../../app/app/Domain/Billing/Billing.php). A zero-total monthly upgrade skips evidence/transaction creation but still requires authorized approval.

```mermaid
sequenceDiagram
  actor Customer
  participant Purchase as Purchases service
  participant DB as MariaDB
  actor Reviewer
  participant Billing
  Customer->>Purchase: Request website plan with idempotency identity
  Purchase->>DB: Lock organization and freeze quote invoice
  Purchase-->>Customer: Payment instructions and pending request
  Customer->>Purchase: Submit payment reference and optional evidence
  Purchase->>DB: Record submission and pending verification
  Reviewer->>Reviewer: Check trusted external transaction
  Reviewer->>Purchase: Approve exact amount currency identity and reason
  Purchase->>Purchase: Authorize payment and subscription management
  Purchase->>DB: Lock and reject reused transaction
  Purchase->>Billing: Settle matching open invoice
  Billing->>DB: Create paid coverage entitlement snapshot and usage
  Purchase->>DB: Save decision audit and outbox
  Purchase-->>Reviewer: Approved
```

## Renewal and downgrade

Sources: [renewals](../../app/app/Domain/Billing/Renewals.php), [lifecycle](../../app/app/Domain/Notifications/Lifecycle.php).

```mermaid
sequenceDiagram
  actor Customer
  participant Billing
  participant DB as MariaDB
  participant Scheduler
  Customer->>Billing: Schedule lower plan or next interval
  Billing->>DB: Save scheduled change at current period end
  Note over DB: Current prepaid terms remain intact
  Scheduler->>Billing: Reconcile due renewal
  Billing->>DB: Create renewal purchase and invoice using scheduled terms
  Customer->>Billing: Submit renewal evidence
  Note over Billing: Authorized reviewer settles payment separately
  Billing->>DB: Save future paid period
  Scheduler->>Billing: Reconcile when future period starts
  Billing->>DB: Apply period and scheduled change
```

## Website indexing and publication

Sources: [crawler](../../app/app/AI/Crawling/WebsiteCrawler.php), [indexer](../../app/app/AI/Ingestion/KnowledgeIndexer.php), [publishing](../../app/app/Http/Controllers/ChatbotPublishingController.php).

```mermaid
sequenceDiagram
  actor Owner
  participant Web as Laravel
  participant Crawl as Crawl job
  participant Index as Index job
  participant Site as Public website
  participant AI as Ollama and Qdrant
  participant DB as MariaDB
  Note over Owner,Web: New assistant must have required Cloud approval before indexing or preview
  Owner->>Web: Synchronize website
  Web->>Web: Check permissions subscription proof configuration
  Web->>Crawl: Dispatch tenant and sync IDs
  Crawl->>Site: Fetch bounded allowed pages with pinned HTTPS
  Crawl->>DB: Save sources and immutable revisions
  Crawl->>Index: Queue revision IDs
  Index->>AI: Embed chunks and upsert scoped vectors
  Index->>DB: Recheck lease identity source and access then promote
  Owner->>Web: Test and publish
  Web->>DB: Recheck readiness and update published state
  Note over Web,DB: Separate Cloud approval remains a serving requirement
```

## Grounded reply and idempotent retry

Source: [CompletionService](../../app/app/AI/Rag/CompletionService.php).

```mermaid
sequenceDiagram
  actor Caller
  participant Service as CompletionService
  participant DB as MariaDB and usage ledger
  participant Retrieve as Authorized retrieval
  participant Model as Ollama
  Caller->>Service: Question and idempotency key
  Service->>DB: Authorize caller and reserve allowance under lock
  alt Completed retry with same payload
    Service->>Retrieve: Revalidate current evidence
    Service-->>Caller: Project cached response references without charge
  else New request
    Service->>Service: Acquire global inference lock
    Service->>Retrieve: Retrieve own website active SQL-backed evidence
    Retrieve-->>Service: Text and trusted identities
    Service->>Model: Generate cited structured answer
    Service->>Model: Verify grounding
    Service->>DB: Recheck caller access evidence and settle once
    Service-->>Caller: Text and public reference URLs or safe fallback
  end
```


## Queued visitor reply

```mermaid
sequenceDiagram
    participant Browser as Visitor widget
    participant API as Widget API
    participant Redis as Redis chat queue
    participant Worker as AnswerVisitor
    participant AI as Shared AI capacity
    Browser->>API: POST chat (session, Origin, idempotency key)
    API->>API: Authorize and admit bounded request
    API->>Redis: Dispatch opaque request ID
    API-->>Browser: 202 request_id and status
    Redis->>Worker: Deliver job
    Worker->>AI: Acquire serialized capacity and generate
    loop While pending
        Browser->>API: POST chat/status (same session and Origin)
        API-->>Browser: 202 queued or processing
    end
    AI-->>Worker: Verified reply or terminal failure
    Worker->>Worker: Persist encrypted result or failed state
    Browser->>API: POST chat/status
    API-->>Browser: 200 answer or 409 request_failed
    Note over Browser,API: Transient network retries preserve the submission key
```

See [visitor queue behavior and limits](../visitor-chat-queue.md). This sequence describes queued widget replies; studio/private API requests remain synchronous.
