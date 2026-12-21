# Project overview

## Purpose and boundaries

iTechOrbit Cloud is a multi-organization SaaS application with Cloud governance, website-bound commercial access, and the AI Assistant product. It is a Laravel modular monolith, not a microservice application. MariaDB is the authoritative store; Redis coordinates sessions, cache, queues and locks; Qdrant and Ollama provide private AI infrastructure.

An organization may register multiple websites. Each website needs its own product ownership and subscription. Membership does not duplicate commercial ownership. Cloud-role users do not need an organization, and creating an organization assigns an organization role without replacing the user's platform role.

## Technology baseline

Versions below come from the current lockfiles, not a claim about all installed environments.

| Component                     | Locked version / requirement |
| ----------------------------- | ---------------------------- |
| PHP                           | Composer requires `^8.3`     |
| Laravel / Fortify             | 13.39.0 / 1.41.0             |
| Inertia Laravel / Vue adapter | 3.5.2 / 3.9.1                |
| Vue / TypeScript              | 3.5.44 / 5.9.3               |
| Vite / Tailwind               | 8.3.5 / 4.3.3                |
| Node                          | `>=22.12.0`                  |
| Predis / PDF parser           | 3.7.0 / smalot 2.13.1        |
| PHPUnit / Playwright          | 12.5.42 / 1.64.1             |

Sources: [composer.json](../app/composer.json), [composer.lock](../app/composer.lock), [package.json](../app/package.json), [package-lock.json](../app/package-lock.json). Infrastructure image digests are maintained separately in [workspace image pins](../../../infrastructure/images.env) and [application image pins](../docker/images.env).

## Code map

| Location under the application root                                                  | Responsibility                                                                    |
| ------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------- |
| [bootstrap/app.php](../app/bootstrap/app.php), [routes/](../app/routes/)             | Host routing, middleware, API and schedules                                       |
| [app/Http/](../app/app/Http/)                                                        | Controllers, FormRequests and web/API security                                    |
| [app/Domain/](../app/app/Domain/)                                                    | Billing, purchases, organizations, website claims, entitlements and notifications |
| [app/Services/](../app/app/Services/), [app/Access/](../app/app/Access/)             | Shared authorization, workspaces, usage ledger and permission catalog             |
| [app/AI/](../app/app/AI/), [app/Jobs/](../app/app/Jobs/)                             | Crawling, indexing, providers, retrieval and asynchronous operations              |
| [app/Models/](../app/app/Models/), [database/](../app/database/)                     | Eloquent models, schema and essential initialization data                         |
| [resources/js/](../app/resources/js/), [resources/widget/](../app/resources/widget/) | Inertia dashboard and standalone embeddable assistant                             |
| [tests/](../app/tests/)                                                              | Backend, concurrency, provider-fake and browser coverage                          |

## Delivered functionality

| Status                | Functionality                                                                                                                                              |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Implemented           | Registration, email verification, password recovery, MFA, profile/security settings                                                                        |
| Implemented           | Cloud and organization workspaces, relational action permissions, invitations, ownership transfer and scoped support access                                |
| Implemented           | Product/plan versions, manual payment verification, prepaid periods, trials, discounts, renewals and plan changes                                          |
| Implemented           | Website proof/claims, deletion with retained financial history, public-page crawl/index, grounded replies, widget and private API                          |
| Partial               | Automatic charging: interface exists, but the bound gateway rejects collection and webhook verification                                                    |
| Partial               | Production readiness: local safeguards and tests exist; production load, TLS/ingress, operational recovery and abuse qualification remain deployment gates |
| Planned / unavailable | Multi-turn model context, streaming/tool calls, provider-backed refunds and automatic customer credits                                                     |

The UI says **AI Assistant**. Compatibility identifiers such as `Chatbot`, `chatbots`, `ai-chatbot` and public model alias `itech-chatbot` are intentional. Do not rename database/API identifiers as a cosmetic documentation change.
