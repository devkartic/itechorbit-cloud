# Data-flow diagrams

These are logical data-flow views, not assertions that each box is a separately deployed service. Sources: [purchases](../../app/app/Domain/Purchases/Purchases.php), [crawler](../../app/app/AI/Crawling/WebsiteCrawler.php), [indexer](../../app/app/AI/Ingestion/KnowledgeIndexer.php), [completion service](../../app/app/AI/Rag/CompletionService.php).

## Account and commercial records

```mermaid
flowchart LR
  User[Customer] --> Auth[Fortify verification]
  Auth --> Accounts[(Users)]
  Auth --> Mail[Queued verification mail]
  User --> Workspace[Authorized organization and website setup]
  Workspace --> Owned[(Memberships websites product ownership)]
  User --> Quote[Frozen purchase quote]
  Catalog[(Plan versions)] --> Quote
  Quote --> Purchase[(Purchase and open invoice)]
  User --> Evidence[Payment evidence submission]
  Evidence --> Purchase
  Reviewer[Authorized reviewer and trusted transaction] --> Review[Exact identity amount currency validation]
  Purchase --> Review
  Review --> Contract[(Paid period entitlements and transaction)]
  Review --> Events[(Audit and outbox)]
```

## Website synchronization

```mermaid
flowchart TB
  Owner[Authorized website owner] --> Request[Check access proof and crawl configuration]
  Request --> Crawl[Queued bounded public crawl]
  Proof[Current exact-host claim] --> Crawl
  Public[Allowed website pages and robots] --> Crawl
  Crawl --> Sources[(SQL website sources and revision snapshots)]
  Sources --> Index[Queued chunk embedding and upsert]
  Index --> Ollama[Embedding model]
  Index --> Vectors[(Scoped Qdrant points)]
  Vectors --> Promote[Lease scope and access revalidation]
  Promote --> Ready[(Active SQL revision pointers)]
  Crawl --> Progress[Coverage and partial-run status]
  Index --> Progress
```

## Question and response

```mermaid
flowchart LR
  Caller[API key widget session or owner preview] --> Guard[Authorize website and access]
  Guard --> Reserve[(Idempotent usage reservation)]
  Reserve --> Replay{Completed retry}
  Replay -->|Yes| Recheck[Revalidate caller and current evidence]
  Replay -->|No| Retrieve[Scoped retrieval and SQL content validation]
  Vectors[(Derived vectors)] --> Retrieve
  SQL[(Active website text and revisions)] --> Retrieve
  Retrieve --> Generate[Grounded generation and separate verification]
  Generate --> Recheck
  Recheck --> Settle[Settle once or release on unsupported failure]
  Settle --> Saved[(Encrypted completion and diagnostics)]
  Saved --> Output[Text answer and original website references]
```

Replay does not generate or charge again. Failure paths release unconsumed reservations; expiration reconciliation handles abrupt process death. A supported final response is delivered only after current authorization/evidence checks.
