# Database design

## Source of truth

Read migrations in filename order, including alterations and data conversions: [database/migrations/](../app/database/migrations/). Cross-check Eloquent relationships in [app/Models/](../app/app/Models/). The [ER views](diagrams/er-diagram.md) include all 76 observed tables, their primary/foreign keys, and a complete foreign-key reference list. They were reconciled with the 39 applied local migrations on 17 November 2026; no migrations or customer-row exports were run for this task.

## Ownership and integrity

- Users/platform roles are account-wide. Organization membership is the composite `organization_user` pivot with a tenant-owned `role_id`; platform roles do not substitute for membership on private content.
- Business records generally use ULIDs; users, permission and role identities retain numeric keys. `workspace_menus.key`, `api_scopes.code`, `website_claims.hostname` and several pivots use natural/composite primary keys. ULIDs are identifiers, not authorization tokens.
- Child tables commonly repeat `organization_id` and enforce composite parent foreign keys. The server must still authorize every read/write; not every conceptual association is a foreign key.
- `organization_products` uniquely binds organization/product/website. `subscriptions.organization_product_id` is unique; the subscription has many historical `subscription_periods` and one nullable current-period pointer. Do not copy the obsolete organization/product-only uniqueness rule.
- Plan versions and period entitlement pivots preserve contractual terms. `Subscription::limits` is an accessor/mutator over snapshots and overrides, not a current JSON limits column. Old JSON permission/scope/entitlement assignments were normalized by later migrations.
- Website claims use a global hostname primary key. Apex and `www` are separate identities. Draft websites may overlap across organizations; only one current verified claim can serve a host.

## Important constraints

| Constraint                                                             | Why it matters                                                             |
| ---------------------------------------------------------------------- | -------------------------------------------------------------------------- |
| Membership PK `(organization_id,user_id)` and tenant/role FK           | One membership assignment per context; no foreign organization role        |
| Product ownership unique `(organization_id,product_id,website_id)`     | Independent website licensing; retired null-site ownership retains history |
| Plan version unique `(plan_id,version)`                                | Historical offers remain addressable                                       |
| Knowledge source/revision/chunk composite FKs                          | A chunk cannot silently change tenant/assistant provenance                 |
| Active revision pointer FK                                             | Published SQL content belongs to that source and scope                     |
| Payment unique `(method,external_identity_hash)` and purchase identity | A trusted transaction cannot activate multiple requests                    |
| Usage reservation unique `(usage_period_id,idempotency_hash)`          | Retry accounting does not consume twice                                    |
| Outbox event key and delivery recipient uniqueness                     | Stable event/delivery identities support reconciliation                    |

Check exact physical constraint definitions in the ER appendix before writing a migration. Nullable unique keys follow MariaDB null semantics; application locks and explicit predicates remain necessary.

## Storage and deletion

Amounts are integer minor units plus an uppercase currency. Web money fields accept ordinary two-decimal amounts and are converted by [app/Support/MoneyAmount.php](../app/app/Support/MoneyAmount.php); legacy `*_minor` fields retain integer meaning. Percentages are not money.

Questions/responses, MFA material and other sensitive model attributes use their declared Laravel casts. This is selective field encryption, not whole-database encryption. Backups require independent protection and Cloud `APP_KEY` custody.

Website deletion removes scoped operational assistant/knowledge/key records, retires the verified claim, and queues derived artifact cleanup. Existing commercial ownership is detached and retired when financial/subscription records exist; invoices, payments, periods, usage and audit history remain. Financial retention therefore differs from deleting every website-associated row. See [app/Domain/Websites/WebsiteDeletion.php](../app/app/Domain/Websites/WebsiteDeletion.php).

Several migrations deliberately reject destructive `down()` operations. Routine development and deployment use forward migrations; recovery is a reviewed restore/reconciliation process.

## Initialization versus customer data

[database/seeders/DatabaseSeeder.php](../app/database/seeders/DatabaseSeeder.php) calls essential defaults only. [database/seeders/CloudInitializationSeeder.php](../app/database/seeders/CloudInitializationSeeder.php) adds environment-appropriate bootstrap accounts. Organizations, websites, purchases, transactions, knowledge and conversations are created through normal workflows, not required demo seeds. See [initialization](08-development-and-deployment.md#initialization).


## Temporary visitor queue storage

`pro_ac_visitor_chat_requests` stores session-scoped idempotent visitor requests, encrypted questions/results, status, generation attempt, expiry and timestamps. Its unique `(widget_session_id, request_key)` identity prevents duplicate submissions. The existing session/organization identifiers are indexed; retention migration `2026_12_23_000001_index_visitor_request_retention` adds `(updated_at, id)` for indexed 500-row age batches. These identifiers are logical associations in this table, not new foreign-key constraints.

```mermaid
erDiagram
    pro_ac_widget_sessions ||--o{ pro_ac_visitor_chat_requests : "logical session association"
    pro_ac_visitor_chat_requests {
        char id PK
        char organization_id
        char chatbot_id
        char widget_session_id
        string request_key "unique with session"
        text question "encrypted"
        text result "encrypted nullable"
        string status
        int generation_attempt
        timestamp expires_at
        timestamp updated_at "retention index with id"
    }
```
