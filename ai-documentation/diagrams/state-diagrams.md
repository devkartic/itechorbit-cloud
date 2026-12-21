# Lifecycle state diagrams

These views show important transitions, not an API allowing arbitrary state assignment. Status names intentionally preserve spelling differences: purchases use `cancelled`, subscriptions use `canceled`. Guards and locks in services determine whether an edge is allowed.

## Purchase and approval

Source: [Purchases](../../app/app/Domain/Purchases/Purchases.php). Zero-total eligible upgrades start directly in `pending_verification`. Submitted requests are not silently auto-expired; reviewers must reconcile them.

```mermaid
stateDiagram-v2
  [*] --> pending_payment: frozen initial or renewal request
  [*] --> pending_verification: zero-total monthly upgrade
  pending_payment --> pending_verification: evidence submitted
  pending_payment --> cancelled: customer cancellation
  pending_payment --> expired: unpaid quote expires
  pending_verification --> under_review: reviewer decision
  pending_verification --> information_required: reviewer requests details
  under_review --> information_required: reviewer requests details
  information_required --> pending_verification: resubmit
  information_required --> cancelled: customer cancellation
  information_required --> expired: unpaid quote expires
  pending_verification --> approved: authorized settlement
  under_review --> approved: authorized settlement
  pending_verification --> rejected: reviewer rejection
  under_review --> rejected: reviewer rejection
```

## Subscription and serving eligibility

Sources: [ProductAccess](../../app/app/Domain/Subscriptions/ProductAccess.php), [Billing](../../app/app/Domain/Billing/Billing.php), [Renewals](../../app/app/Domain/Billing/Renewals.php), [Subscriptions](../../app/app/Services/Subscriptions.php).

```mermaid
stateDiagram-v2
  [*] --> pending: legacy request without coverage
  [*] --> trialing: eligible trial
  [*] --> active: paid settlement or complimentary grant
  pending --> active: verified paid settlement
  trialing --> active: convert to paid or complimentary
  trialing --> expired: trial ends
  trialing --> canceled: cancel at end
  active --> active: settled renewal or eligible upgrade
  active --> past_due: paid period ends unpaid
  past_due --> suspended: grace ends
  active --> expired: non-paid coverage ends
  active --> canceled: cancellation takes effect
  active --> suspended: administrative suspension
  trialing --> suspended: administrative suspension
  suspended --> trialing: restore unexpired trial
  past_due --> active: eligible paid settlement
  suspended --> active: authorized restoration or reactivation
  canceled --> active: eligible reactivation
  expired --> active: eligible reactivation
```

`access_kind`, coverage dates, administrative suspension, website claim, assistant approval, publication, feature flags and allowance are independent guards. `past_due` grace does not allow unpaid AI use. A future paid period becomes effective at its start; a scheduled downgrade alone never grants coverage.

## Invoice and trial

Sources: [Billing](../../app/app/Domain/Billing/Billing.php), [Purchases](../../app/app/Domain/Purchases/Purchases.php), [Lifecycle](../../app/app/Domain/Notifications/Lifecycle.php).

```mermaid
stateDiagram-v2
  state Invoice {
    [*] --> open
    open --> paid: verified settlement
    open --> void: rejected cancelled expired or deleted-site request
  }
  state Trial {
    [*] --> active_trial
    active_trial --> expired_trial: deadline
    active_trial --> converted: another access period
    }
```

Trial labels `active_trial` and `expired_trial` represent stored `active` and `expired` states, avoiding ambiguity with subscription states in this combined diagram. Original trial records remain retained.

## Crawl and revision

Sources: [WebsiteCrawler](../../app/app/AI/Crawling/WebsiteCrawler.php), [ManualKnowledge](../../app/app/AI/Ingestion/ManualKnowledge.php), [KnowledgeIndexer](../../app/app/AI/Ingestion/KnowledgeIndexer.php).

```mermaid
stateDiagram-v2
  state Crawl {
    [*] --> queued
    queued --> crawling: worker starts
    crawling --> queued: bounded batch continues
    crawling --> completed: frontier exhausted
    crawling --> partial: safety or page budget reached
    queued --> failed: rejected configuration or stale work
    crawling --> failed: terminal crawl failure
  }
  state Revision {
    [*] --> pending_index
    pending_index --> obsolete: changed or disabled source
    pending_index --> failed_index: access no longer active
    pending_index --> indexing: acquire fenced lease
    indexing --> ready: complete upsert and revalidation
    indexing --> failed_index: failed operation
    failed_index --> indexing: guarded retry
    indexing --> obsolete: source or configuration changed
  }
```

`pending_index` and `failed_index` label stored revision states `pending` and `failed`. A ready revision becomes the source's active pointer only after guarded promotion. Last good revisions can remain active after a failed replacement; completed crawling does not mean indexing is ready. See [coverage behavior](../05-business-workflows.md#activate-and-operate-the-ai-assistant).
