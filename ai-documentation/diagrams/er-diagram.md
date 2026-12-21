# Physical ER diagrams

Verified 17 November 2026 from all 39 repository migrations, Eloquent models and read-only local schema metadata. All **76 tables** are represented below, including framework persistence. No customer rows are included.

These are key-focused physical views, not complete column dictionaries. `PK` marks primary-key membership and `FK` marks a declared foreign-key column; a column can have both. Mermaid types simplify SQL types. Domain views draw only foreign keys whose endpoints occur in that view; the appendix lists **all** foreign-key constraints, including cross-domain and composite references. No edge is inferred merely from a column name.

Edges show a required (`||`) or nullable (`|o`) parent and zero-or-more (`o{`) children, narrowed to zero-or-one (`o|`) when a primary/unique key is contained in the referencing columns. Deletion actions apply to the exact constraint, not a whole conceptual module.

Sources: [migrations](../../app/database/migrations/), [models](../../app/app/Models/), [database guide](../03-database-design.md).

## Identity and platform access

```mermaid
erDiagram
  users {
    bigint id PK
    bigint platform_role_id FK "nullable"
  }
  access_roles {
    bigint id PK
  }
  permissions {
    bigint id PK
  }
  role_permissions {
    bigint role_id PK,FK
    bigint permission_id PK,FK
  }
  role_delegable_permissions {
    bigint role_id PK,FK
    bigint permission_id PK,FK
  }
  api_scopes {
    varchar code PK
  }
  workspace_menus {
    varchar key PK
  }
  password_reset_tokens {
    varchar email PK
  }
  sessions {
    varchar id PK
  }
  permissions ||--o{ role_delegable_permissions : permission_id
  access_roles ||--o{ role_delegable_permissions : role_id
  permissions ||--o{ role_permissions : permission_id
  access_roles ||--o{ role_permissions : role_id
  access_roles |o--o{ users : platform_role_id
```

## Organization membership

```mermaid
erDiagram
  organizations {
    char id PK
    bigint onboarding_user_id FK "nullable"
  }
  organization_roles {
    bigint id PK
    char organization_id FK
  }
  organization_user {
    char organization_id PK,FK
    bigint user_id PK,FK
    bigint role_id FK
  }
  organization_role_permissions {
    bigint role_id PK,FK
    bigint permission_id PK,FK
  }
  organization_allowed_permissions {
    char organization_id PK,FK
    bigint permission_id PK,FK
  }
  organization_branding {
    char organization_id PK,FK
  }
  organizations ||--o{ organization_allowed_permissions : organization_id
  organizations ||--o| organization_branding : organization_id
  organization_roles ||--o{ organization_role_permissions : role_id
  organizations ||--o{ organization_roles : organization_id
  organizations ||--o{ organization_user : organization_id
  organization_roles ||--o{ organization_user : organization_id_role_id
```

## Invitations ownership and support

```mermaid
erDiagram
  access_invitations {
    char id PK
    char organization_id FK "nullable"
    bigint platform_role_id FK "nullable"
    bigint organization_role_id FK "nullable"
    bigint invited_by FK
  }
  organization_registration_requests {
    char id PK
    char organization_id FK
    char access_invitation_id FK
    char plan_id FK "nullable"
    bigint created_by FK
  }
  organization_ownership_transfers {
    char id PK
    char organization_id FK
    bigint initiated_by FK
    bigint recipient_id FK
  }
  support_access_sessions {
    char id PK
    char organization_id FK
    bigint requested_by FK
    bigint approved_by FK "nullable"
  }
  support_access_permissions {
    char support_access_session_id PK,FK
    bigint permission_id PK,FK
  }
  access_invitations ||--o| organization_registration_requests : access_invitation_id
  support_access_sessions ||--o{ support_access_permissions : support_access_session_id
```

## Catalog and entitlement definitions

```mermaid
erDiagram
  products {
    char id PK
  }
  product_features {
    char id PK
    char product_id FK
  }
  feature_permissions {
    char product_feature_id PK,FK
    bigint permission_id PK,FK
  }
  plans {
    char id PK
    char product_id FK
  }
  plan_versions {
    char id PK
    char plan_id FK
    char product_id FK
  }
  plan_entitlements {
    char product_id FK
    char plan_version_id PK,FK
    char product_feature_id PK,FK
  }
  trial_campaigns {
    char id PK
    char plan_id FK
  }
  product_features ||--o{ feature_permissions : product_feature_id
  products ||--o{ plan_entitlements : product_id
  plan_versions ||--o{ plan_entitlements : product_id_plan_version_id
  product_features ||--o{ plan_entitlements : product_id_product_feature_id
  plans ||--o{ plan_versions : plan_id
  products ||--o{ plan_versions : product_id
  plans ||--o{ plan_versions : product_id_plan_id
  products ||--o{ plans : product_id
  products ||--o{ product_features : product_id
  plans ||--o{ trial_campaigns : plan_id
```

## Promotion definitions

```mermaid
erDiagram
  promotion_campaigns {
    char id PK
  }
  promotion_codes {
    char id PK
    char promotion_campaign_id FK
  }
  promotion_plans {
    char promotion_campaign_id PK,FK
    char plan_id PK,FK
  }
  promotion_organizations {
    char promotion_campaign_id PK,FK
    char organization_id PK,FK
  }
  promotion_campaigns ||--o{ promotion_codes : promotion_campaign_id
  promotion_campaigns ||--o{ promotion_organizations : promotion_campaign_id
  promotion_campaigns ||--o{ promotion_plans : promotion_campaign_id
```

## Contracts and period snapshots

```mermaid
erDiagram
  organization_products {
    char id PK
    char organization_id FK
    char product_id FK
    char website_id FK "nullable"
  }
  subscriptions {
    char id PK
    char organization_id FK
    char product_id FK
    char plan_id FK
    char organization_product_id FK "nullable"
    char plan_version_id FK "nullable"
    char current_period_id FK "nullable"
  }
  subscription_periods {
    char id PK
    char organization_id FK
    char subscription_id FK
    char plan_version_id FK "nullable"
  }
  period_entitlements {
    char organization_id FK
    char subscription_period_id PK,FK
    char product_feature_id PK,FK
  }
  subscription_trials {
    char id PK
    char organization_id FK
    char organization_product_id FK
    char subscription_period_id FK
    char trial_campaign_id FK "nullable"
  }
  subscription_periods ||--o{ period_entitlements : organization_id_subscription_period_id
  subscriptions ||--o{ subscription_periods : organization_id_subscription_id
  subscription_periods ||--o{ subscription_trials : organization_id_subscription_period_id
  organization_products ||--o| subscription_trials : organization_id_organization_product_id
  organization_products |o--o| subscriptions : organization_id_product_id_organization_product_id
  subscription_periods |o--o{ subscriptions : organization_id_current_period_id
```

## Usage and temporary overrides

```mermaid
erDiagram
  organization_entitlement_overrides {
    char id PK
    char organization_id FK
    char subscription_period_id FK
    char product_feature_id FK
    bigint created_by FK
  }
  entitlement_events {
    char id PK
    char organization_id FK
    char organization_entitlement_override_id FK
    bigint actor_id FK
  }
  usage_periods {
    char id PK
    char organization_id FK
    char subscription_id FK
    char subscription_period_id FK "nullable"
  }
  usage_reservations {
    char id PK
    char organization_id FK
    char usage_period_id FK
  }
  organization_entitlement_overrides ||--o{ entitlement_events : organization_entitlement_override_id
  usage_periods ||--o{ usage_reservations : organization_id_usage_period_id
```

## Contract changes and discounts

```mermaid
erDiagram
  subscription_plan_changes {
    char id PK
    char organization_id FK
    char subscription_id FK
    char from_plan_version_id FK
    char to_plan_version_id FK
    bigint changed_by FK
  }
  subscription_discounts {
    char id PK
    char organization_id FK
    char subscription_id FK
    char promotion_redemption_id FK
  }
```

## Purchases and invoices

```mermaid
erDiagram
  purchase_requests {
    char id PK
    char organization_id FK
    char product_id FK
    char organization_product_id FK
    char plan_version_id FK
    bigint requested_by FK
    bigint reviewed_by FK "nullable"
    char base_period_id FK "nullable"
  }
  payment_submissions {
    char id PK
    char organization_id FK
    char purchase_request_id FK
  }
  payment_verifications {
    char id PK
    char organization_id FK
    char purchase_request_id FK
    bigint verified_by FK
  }
  payment_transactions {
    char id PK
    char organization_id FK
    char purchase_request_id FK
  }
  complimentary_grants {
    char id PK
    char organization_id FK
    char subscription_period_id FK
    bigint approved_by FK
  }
  invoices {
    char id PK
    char organization_id FK
    char purchase_request_id FK
  }
  invoice_items {
    char id PK
    char invoice_id FK
  }
  promotion_redemptions {
    char id PK
    char promotion_campaign_id FK
    char organization_id FK
    char purchase_request_id FK
  }
  retired_payment_identities {
    varchar method PK
    char external_identity_hash PK
  }
  consumed_website_trials {
    char fingerprint PK
  }
  invoices ||--o{ invoice_items : invoice_id
  purchase_requests ||--o| invoices : organization_id_purchase_request_id
  purchase_requests ||--o{ payment_submissions : organization_id_purchase_request_id
  purchase_requests ||--o| payment_transactions : organization_id_purchase_request_id
  purchase_requests ||--o{ payment_verifications : organization_id_purchase_request_id
  purchase_requests ||--o| promotion_redemptions : organization_id_purchase_request_id
```

## Websites and assistant knowledge

```mermaid
erDiagram
  websites {
    char id PK
    char organization_id FK
  }
  website_claims {
    varchar hostname PK
    char organization_id FK "nullable"
    char website_id FK "nullable"
  }
  website_claim_transfers {
    char id PK
    varchar hostname FK
    char from_organization_id FK "nullable"
    char to_organization_id FK
    char target_website_id FK "nullable"
    bigint requested_by FK
    bigint approved_by FK "nullable"
    bigint disputed_by FK "nullable"
  }
  chatbots {
    char id PK
    char organization_id FK
    char website_id FK
    bigint admin_approved_by FK "nullable"
  }
  website_syncs {
    char id PK
    char organization_id FK
    char chatbot_id FK
  }
  knowledge_sources {
    char id PK,FK
    char organization_id FK
    char chatbot_id FK
    char active_revision_id FK "nullable"
  }
  knowledge_revisions {
    char id PK
    char organization_id FK
    char chatbot_id FK
    char source_id FK
  }
  knowledge_chunks {
    char id PK
    char organization_id FK
    char chatbot_id FK
    char revision_id FK
  }
  website_cleanup_tasks {
    char id PK
    char organization_id FK
  }
  websites ||--o{ chatbots : organization_id_website_id
  knowledge_revisions ||--o{ knowledge_chunks : organization_id_chatbot_id_revision_id
  knowledge_sources ||--o{ knowledge_revisions : organization_id_chatbot_id_source_id
  chatbots ||--o{ knowledge_sources : organization_id_chatbot_id
  knowledge_revisions |o--o| knowledge_sources : organization_id_chatbot_id_id_active_revision_id
  website_claims ||--o{ website_claim_transfers : hostname
  websites |o--o{ website_claim_transfers : target_website_id
  websites |o--o| website_claims : website_id
  chatbots ||--o{ website_syncs : organization_id_chatbot_id
```

## Assistant requests and delivery

```mermaid
erDiagram
  api_keys {
    char id PK
    char organization_id FK
    char website_id FK "nullable"
  }
  api_key_scopes {
    char api_key_id PK,FK
    varchar scope_code PK,FK
  }
  widget_sessions {
    char id PK
    char organization_id FK
    char chatbot_id FK
  }
  chat_completions {
    char id PK
    char organization_id FK
    char chatbot_id FK
    char reservation_id FK
    char widget_session_id FK "nullable"
  }
  ai_inference_runs {
    char id PK
    char organization_id FK
    char chat_completion_id FK "nullable"
    char knowledge_revision_id FK "nullable"
  }
  audit_events {
    char id PK
    char organization_id FK "nullable"
    bigint actor_id FK "nullable"
  }
  outbox_events {
    char id PK
    char organization_id FK "nullable"
  }
  outbox_event_recipients {
    char outbox_event_id PK,FK
    bigint user_id PK,FK
  }
  notification_deliveries {
    char id PK
    char outbox_event_id FK
    bigint user_id FK
  }
  chat_completions |o--o{ ai_inference_runs : organization_id_chat_completion_id
  api_keys ||--o{ api_key_scopes : api_key_id
  widget_sessions |o--o{ chat_completions : organization_id_chatbot_id_widget_session_id
  outbox_events ||--o{ notification_deliveries : outbox_event_id
  outbox_events ||--o{ outbox_event_recipients : outbox_event_id
```

## Framework persistence

```mermaid
erDiagram
  migrations {
    int id PK
  }
  cache {
    varchar key PK
  }
  cache_locks {
    varchar key PK
  }
  jobs {
    bigint id PK
  }
  job_batches {
    varchar id PK
  }
  failed_jobs {
    bigint id PK
  }
```

## Complete foreign-key constraints

Composite columns are ordered as declared. All observed update actions are shown alongside deletion behavior; application authorization is additional.

| Referencing table and columns                                                 | Referenced table and columns                                      | Delete / update     |
| ----------------------------------------------------------------------------- | ----------------------------------------------------------------- | ------------------- |
| `access_invitations(invited_by)`                                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `access_invitations(organization_id)`                                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `access_invitations(organization_id, organization_role_id)`                   | `organization_roles(organization_id, id)`                         | RESTRICT / RESTRICT |
| `access_invitations(platform_role_id)`                                        | `access_roles(id)`                                                | RESTRICT / RESTRICT |
| `ai_inference_runs(organization_id)`                                          | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `ai_inference_runs(organization_id, chat_completion_id)`                      | `chat_completions(organization_id, id)`                           | RESTRICT / RESTRICT |
| `ai_inference_runs(organization_id, knowledge_revision_id)`                   | `knowledge_revisions(organization_id, id)`                        | RESTRICT / RESTRICT |
| `api_key_scopes(api_key_id)`                                                  | `api_keys(id)`                                                    | RESTRICT / RESTRICT |
| `api_key_scopes(scope_code)`                                                  | `api_scopes(code)`                                                | RESTRICT / RESTRICT |
| `api_keys(organization_id, website_id)`                                       | `websites(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `api_keys(organization_id)`                                                   | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `audit_events(actor_id)`                                                      | `users(id)`                                                       | RESTRICT / RESTRICT |
| `audit_events(organization_id)`                                               | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `chat_completions(organization_id, chatbot_id)`                               | `chatbots(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `chat_completions(organization_id, reservation_id)`                           | `usage_reservations(organization_id, id)`                         | RESTRICT / RESTRICT |
| `chat_completions(organization_id, chatbot_id, widget_session_id)`            | `widget_sessions(organization_id, chatbot_id, id)`                | RESTRICT / RESTRICT |
| `chatbots(admin_approved_by)`                                                 | `users(id)`                                                       | RESTRICT / RESTRICT |
| `chatbots(organization_id)`                                                   | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `chatbots(organization_id, website_id)`                                       | `websites(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `complimentary_grants(organization_id, subscription_period_id)`               | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `complimentary_grants(approved_by)`                                           | `users(id)`                                                       | RESTRICT / RESTRICT |
| `complimentary_grants(organization_id)`                                       | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `entitlement_events(actor_id)`                                                | `users(id)`                                                       | RESTRICT / RESTRICT |
| `entitlement_events(organization_entitlement_override_id)`                    | `organization_entitlement_overrides(id)`                          | RESTRICT / RESTRICT |
| `entitlement_events(organization_id)`                                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `feature_permissions(permission_id)`                                          | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `feature_permissions(product_feature_id)`                                     | `product_features(id)`                                            | RESTRICT / RESTRICT |
| `invoice_items(invoice_id)`                                                   | `invoices(id)`                                                    | RESTRICT / RESTRICT |
| `invoices(organization_id)`                                                   | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `invoices(organization_id, purchase_request_id)`                              | `purchase_requests(organization_id, id)`                          | RESTRICT / RESTRICT |
| `knowledge_chunks(organization_id, chatbot_id, revision_id)`                  | `knowledge_revisions(organization_id, chatbot_id, id)`            | RESTRICT / RESTRICT |
| `knowledge_revisions(organization_id, chatbot_id, source_id)`                 | `knowledge_sources(organization_id, chatbot_id, id)`              | RESTRICT / RESTRICT |
| `knowledge_sources(organization_id, chatbot_id)`                              | `chatbots(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `knowledge_sources(organization_id, chatbot_id, id, active_revision_id)`      | `knowledge_revisions(organization_id, chatbot_id, source_id, id)` | RESTRICT / RESTRICT |
| `notification_deliveries(outbox_event_id)`                                    | `outbox_events(id)`                                               | RESTRICT / RESTRICT |
| `notification_deliveries(user_id)`                                            | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organization_allowed_permissions(organization_id)`                           | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_allowed_permissions(permission_id)`                             | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `organization_branding(organization_id)`                                      | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_entitlement_overrides(created_by)`                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organization_entitlement_overrides(organization_id)`                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_entitlement_overrides(product_feature_id)`                      | `product_features(id)`                                            | RESTRICT / RESTRICT |
| `organization_entitlement_overrides(organization_id, subscription_period_id)` | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `organization_ownership_transfers(initiated_by)`                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organization_ownership_transfers(organization_id)`                           | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_ownership_transfers(recipient_id)`                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organization_products(organization_id)`                                      | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_products(product_id)`                                           | `products(id)`                                                    | RESTRICT / RESTRICT |
| `organization_products(organization_id, website_id)`                          | `websites(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `organization_registration_requests(access_invitation_id)`                    | `access_invitations(id)`                                          | RESTRICT / RESTRICT |
| `organization_registration_requests(created_by)`                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organization_registration_requests(organization_id)`                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_registration_requests(plan_id)`                                 | `plans(id)`                                                       | RESTRICT / RESTRICT |
| `organization_role_permissions(permission_id)`                                | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `organization_role_permissions(role_id)`                                      | `organization_roles(id)`                                          | RESTRICT / RESTRICT |
| `organization_roles(organization_id)`                                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_user(organization_id)`                                          | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `organization_user(organization_id, role_id)`                                 | `organization_roles(organization_id, id)`                         | RESTRICT / RESTRICT |
| `organization_user(user_id)`                                                  | `users(id)`                                                       | RESTRICT / RESTRICT |
| `organizations(onboarding_user_id)`                                           | `users(id)`                                                       | RESTRICT / RESTRICT |
| `outbox_event_recipients(outbox_event_id)`                                    | `outbox_events(id)`                                               | RESTRICT / RESTRICT |
| `outbox_event_recipients(user_id)`                                            | `users(id)`                                                       | RESTRICT / RESTRICT |
| `outbox_events(organization_id)`                                              | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `payment_submissions(organization_id)`                                        | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `payment_submissions(organization_id, purchase_request_id)`                   | `purchase_requests(organization_id, id)`                          | RESTRICT / RESTRICT |
| `payment_transactions(organization_id)`                                       | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `payment_transactions(organization_id, purchase_request_id)`                  | `purchase_requests(organization_id, id)`                          | RESTRICT / RESTRICT |
| `payment_verifications(organization_id, purchase_request_id)`                 | `purchase_requests(organization_id, id)`                          | RESTRICT / RESTRICT |
| `payment_verifications(organization_id)`                                      | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `payment_verifications(verified_by)`                                          | `users(id)`                                                       | RESTRICT / RESTRICT |
| `period_entitlements(organization_id, subscription_period_id)`                | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `period_entitlements(organization_id)`                                        | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `period_entitlements(product_feature_id)`                                     | `product_features(id)`                                            | RESTRICT / RESTRICT |
| `plan_entitlements(product_id)`                                               | `products(id)`                                                    | RESTRICT / RESTRICT |
| `plan_entitlements(product_id, plan_version_id)`                              | `plan_versions(product_id, id)`                                   | RESTRICT / RESTRICT |
| `plan_entitlements(product_id, product_feature_id)`                           | `product_features(product_id, id)`                                | RESTRICT / RESTRICT |
| `plan_versions(plan_id)`                                                      | `plans(id)`                                                       | RESTRICT / RESTRICT |
| `plan_versions(product_id)`                                                   | `products(id)`                                                    | RESTRICT / RESTRICT |
| `plan_versions(product_id, plan_id)`                                          | `plans(product_id, id)`                                           | RESTRICT / RESTRICT |
| `plans(product_id)`                                                           | `products(id)`                                                    | RESTRICT / RESTRICT |
| `product_features(product_id)`                                                | `products(id)`                                                    | RESTRICT / RESTRICT |
| `promotion_codes(promotion_campaign_id)`                                      | `promotion_campaigns(id)`                                         | RESTRICT / RESTRICT |
| `promotion_organizations(organization_id)`                                    | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `promotion_organizations(promotion_campaign_id)`                              | `promotion_campaigns(id)`                                         | RESTRICT / RESTRICT |
| `promotion_plans(plan_id)`                                                    | `plans(id)`                                                       | RESTRICT / RESTRICT |
| `promotion_plans(promotion_campaign_id)`                                      | `promotion_campaigns(id)`                                         | RESTRICT / RESTRICT |
| `promotion_redemptions(organization_id)`                                      | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `promotion_redemptions(promotion_campaign_id)`                                | `promotion_campaigns(id)`                                         | RESTRICT / RESTRICT |
| `promotion_redemptions(organization_id, purchase_request_id)`                 | `purchase_requests(organization_id, id)`                          | RESTRICT / RESTRICT |
| `purchase_requests(organization_id, base_period_id)`                          | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `purchase_requests(organization_id, product_id, organization_product_id)`     | `organization_products(organization_id, product_id, id)`          | RESTRICT / RESTRICT |
| `purchase_requests(organization_id)`                                          | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `purchase_requests(product_id)`                                               | `products(id)`                                                    | RESTRICT / RESTRICT |
| `purchase_requests(product_id, plan_version_id)`                              | `plan_versions(product_id, id)`                                   | RESTRICT / RESTRICT |
| `purchase_requests(requested_by)`                                             | `users(id)`                                                       | RESTRICT / RESTRICT |
| `purchase_requests(reviewed_by)`                                              | `users(id)`                                                       | RESTRICT / RESTRICT |
| `role_delegable_permissions(permission_id)`                                   | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `role_delegable_permissions(role_id)`                                         | `access_roles(id)`                                                | RESTRICT / RESTRICT |
| `role_permissions(permission_id)`                                             | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `role_permissions(role_id)`                                                   | `access_roles(id)`                                                | RESTRICT / RESTRICT |
| `subscription_discounts(organization_id, subscription_id)`                    | `subscriptions(organization_id, id)`                              | RESTRICT / RESTRICT |
| `subscription_discounts(organization_id)`                                     | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `subscription_discounts(promotion_redemption_id)`                             | `promotion_redemptions(id)`                                       | RESTRICT / RESTRICT |
| `subscription_periods(organization_id)`                                       | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `subscription_periods(organization_id, subscription_id)`                      | `subscriptions(organization_id, id)`                              | RESTRICT / RESTRICT |
| `subscription_periods(plan_version_id)`                                       | `plan_versions(id)`                                               | RESTRICT / RESTRICT |
| `subscription_plan_changes(organization_id, subscription_id)`                 | `subscriptions(organization_id, id)`                              | RESTRICT / RESTRICT |
| `subscription_plan_changes(changed_by)`                                       | `users(id)`                                                       | RESTRICT / RESTRICT |
| `subscription_plan_changes(from_plan_version_id)`                             | `plan_versions(id)`                                               | RESTRICT / RESTRICT |
| `subscription_plan_changes(organization_id)`                                  | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `subscription_plan_changes(to_plan_version_id)`                               | `plan_versions(id)`                                               | RESTRICT / RESTRICT |
| `subscription_trials(organization_id, subscription_period_id)`                | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `subscription_trials(organization_id, organization_product_id)`               | `organization_products(organization_id, id)`                      | RESTRICT / RESTRICT |
| `subscription_trials(organization_id)`                                        | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `subscription_trials(trial_campaign_id)`                                      | `trial_campaigns(id)`                                             | RESTRICT / RESTRICT |
| `subscriptions(organization_id, product_id, organization_product_id)`         | `organization_products(organization_id, product_id, id)`          | RESTRICT / RESTRICT |
| `subscriptions(organization_id, current_period_id)`                           | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `subscriptions(organization_id)`                                              | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `subscriptions(product_id)`                                                   | `products(id)`                                                    | RESTRICT / RESTRICT |
| `subscriptions(product_id, plan_id)`                                          | `plans(product_id, id)`                                           | RESTRICT / RESTRICT |
| `subscriptions(product_id, plan_version_id)`                                  | `plan_versions(product_id, id)`                                   | RESTRICT / RESTRICT |
| `support_access_permissions(permission_id)`                                   | `permissions(id)`                                                 | RESTRICT / RESTRICT |
| `support_access_permissions(support_access_session_id)`                       | `support_access_sessions(id)`                                     | RESTRICT / RESTRICT |
| `support_access_sessions(approved_by)`                                        | `users(id)`                                                       | RESTRICT / RESTRICT |
| `support_access_sessions(organization_id)`                                    | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `support_access_sessions(requested_by)`                                       | `users(id)`                                                       | RESTRICT / RESTRICT |
| `trial_campaigns(plan_id)`                                                    | `plans(id)`                                                       | RESTRICT / RESTRICT |
| `usage_periods(organization_id)`                                              | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `usage_periods(organization_id, subscription_id)`                             | `subscriptions(organization_id, id)`                              | RESTRICT / RESTRICT |
| `usage_periods(organization_id, subscription_period_id)`                      | `subscription_periods(organization_id, id)`                       | RESTRICT / RESTRICT |
| `usage_reservations(organization_id)`                                         | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `usage_reservations(organization_id, usage_period_id)`                        | `usage_periods(organization_id, id)`                              | RESTRICT / RESTRICT |
| `users(platform_role_id)`                                                     | `access_roles(id)`                                                | RESTRICT / RESTRICT |
| `website_claim_transfers(approved_by)`                                        | `users(id)`                                                       | RESTRICT / RESTRICT |
| `website_claim_transfers(disputed_by)`                                        | `users(id)`                                                       | RESTRICT / RESTRICT |
| `website_claim_transfers(from_organization_id)`                               | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `website_claim_transfers(hostname)`                                           | `website_claims(hostname)`                                        | RESTRICT / RESTRICT |
| `website_claim_transfers(requested_by)`                                       | `users(id)`                                                       | RESTRICT / RESTRICT |
| `website_claim_transfers(target_website_id)`                                  | `websites(id)`                                                    | SET NULL / RESTRICT |
| `website_claim_transfers(to_organization_id)`                                 | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `website_claims(organization_id)`                                             | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `website_claims(website_id)`                                                  | `websites(id)`                                                    | SET NULL / RESTRICT |
| `website_cleanup_tasks(organization_id)`                                      | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `website_syncs(organization_id, chatbot_id)`                                  | `chatbots(organization_id, id)`                                   | RESTRICT / RESTRICT |
| `websites(organization_id)`                                                   | `organizations(id)`                                               | RESTRICT / RESTRICT |
| `widget_sessions(organization_id, chatbot_id)`                                | `chatbots(organization_id, id)`                                   | RESTRICT / RESTRICT |

## Unique-key constraints

Primary keys are shown in the diagrams. The following additional unique indexes enforce business identity; no uniqueness is inferred from Eloquent relationships.

| Table                                | Unique columns                               |
| ------------------------------------ | -------------------------------------------- |
| `access_invitations`                 | `token_hash`                                 |
| `access_roles`                       | `key`                                        |
| `api_keys`                           | `token_hash`                                 |
| `chat_completions`                   | `reservation_id`                             |
| `chat_completions`                   | `organization_id, id`                        |
| `chatbots`                           | `organization_id, id`                        |
| `chatbots`                           | `public_id`                                  |
| `failed_jobs`                        | `uuid`                                       |
| `invoices`                           | `purchase_request_id`                        |
| `knowledge_chunks`                   | `revision_id, position`                      |
| `knowledge_revisions`                | `source_id, fingerprint`                     |
| `knowledge_revisions`                | `organization_id, chatbot_id, source_id, id` |
| `knowledge_revisions`                | `organization_id, chatbot_id, id`            |
| `knowledge_revisions`                | `organization_id, id`                        |
| `knowledge_sources`                  | `organization_id, chatbot_id, id`            |
| `knowledge_sources`                  | `organization_id, chatbot_id, url_hash`      |
| `notification_deliveries`            | `outbox_event_id, user_id`                   |
| `organization_products`              | `organization_id, id`                        |
| `organization_products`              | `organization_id, product_id, id`            |
| `organization_products`              | `organization_id, product_id, website_id`    |
| `organization_registration_requests` | `access_invitation_id`                       |
| `organization_registration_requests` | `organization_id`                            |
| `organization_roles`                 | `organization_id, id`                        |
| `organization_roles`                 | `organization_id, key`                       |
| `outbox_events`                      | `event_key`                                  |
| `payment_transactions`               | `method, external_identity_hash`             |
| `payment_transactions`               | `purchase_request_id`                        |
| `permissions`                        | `code`                                       |
| `plan_versions`                      | `plan_id, version`                           |
| `plan_versions`                      | `product_id, id`                             |
| `plans`                              | `product_id, code`                           |
| `plans`                              | `product_id, id`                             |
| `product_features`                   | `product_id, code`                           |
| `product_features`                   | `product_id, id`                             |
| `products`                           | `code`                                       |
| `promotion_codes`                    | `code`                                       |
| `promotion_redemptions`              | `purchase_request_id`                        |
| `purchase_requests`                  | `organization_product_id, idempotency_hash`  |
| `purchase_requests`                  | `cycle_key`                                  |
| `purchase_requests`                  | `organization_id, id`                        |
| `subscription_discounts`             | `promotion_redemption_id`                    |
| `subscription_discounts`             | `subscription_id`                            |
| `subscription_periods`               | `organization_id, id`                        |
| `subscription_trials`                | `organization_product_id`                    |
| `subscriptions`                      | `organization_product_id`                    |
| `subscriptions`                      | `organization_id, id`                        |
| `trial_campaigns`                    | `code`                                       |
| `usage_periods`                      | `organization_id, id`                        |
| `usage_periods`                      | `subscription_period_id, starts_at`          |
| `usage_reservations`                 | `organization_id, id`                        |
| `usage_reservations`                 | `usage_period_id, idempotency_hash`          |
| `users`                              | `email`                                      |
| `website_claims`                     | `website_id`                                 |
| `websites`                           | `organization_id, id`                        |
| `websites`                           | `organization_id, origin`                    |
| `widget_sessions`                    | `organization_id, chatbot_id, id`            |
| `widget_sessions`                    | `token_hash`                                 |
