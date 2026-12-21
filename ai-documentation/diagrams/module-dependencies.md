# Module dependencies

Arrows mean calls or required policy/configuration, not package inheritance. Controllers may orchestrate several modules; all modules share one Laravel application and MariaDB database.

```mermaid
flowchart TB
  UI[Inertia controllers and widget API] --> Access[Access and workspace services]
  UI --> Org[Organizations and website claims]
  UI --> Purchase[Purchases]
  UI --> Assistant[AI Assistant completion and studio]
  Purchase --> Billing[Billing and renewals]
  Purchase --> Catalog[Product catalog and plan versions]
  Purchase --> ProductAccess[Trial and complimentary access]
  Billing --> Catalog
  Billing --> Entitlement[Period entitlement snapshots]
  ProductAccess --> Entitlement
  Access --> Subscription[Subscription and feature eligibility]
  Assistant --> Subscription
  Assistant --> Usage[Usage ledger]
  Assistant --> Knowledge[Website knowledge retrieval]
  Knowledge --> Claims[Current website claim policy]
  Org --> Claims
  Knowledge --> Providers[Ollama and Qdrant contracts]
  Crawl[Crawling and indexing jobs] --> Claims
  Crawl --> Subscription
  Crawl --> Providers
  Billing --> Events[Audit and business outbox]
  Purchase --> Events
  Org --> Events
  Events --> Delivery[Notification lifecycle and queued mail]
```

Code: [Domain](../../app/app/Domain/), [shared services](../../app/app/Services/), [AI contracts](../../app/app/AI/Contracts/), [provider bindings](../../app/app/Providers/AppServiceProvider.php). See [architecture](../02-system-architecture.md) for process/network boundaries.
