# iTechOrbit Cloud developer documentation

Verified: **17 November 2026**, against the current working tree, dependency locks, migrations, and read-only local schema metadata. This is the canonical application guide. It includes the existing uncommitted AI reference correction; it does not describe only the last Git commit.

## Chatbot update — 22 December 2026

The visitor queue and network recovery documentation was refreshed against commit `2df244b`. See the [visitor chat runbook](visitor-chat-queue.md) for deployment, retry behavior, production observations and unresolved capacity limits. Earlier schema counts and validation records below retain their original dates; they were not reverified by this update.

## Start here

| Guide                                                               | Purpose                                                           |
| ------------------------------------------------------------------- | ----------------------------------------------------------------- |
| [01 · Project overview](01-project-overview.md)                     | Scope, stack, repository map and implementation status            |
| [02 · System architecture](02-system-architecture.md)               | Request boundaries, domain services, jobs and infrastructure      |
| [03 · Database design](03-database-design.md)                       | Tables, keys, constraints, ownership and retention                |
| [04 · Modules and features](04-modules-and-features.md)             | Feature-to-code map and role-specific workspaces                  |
| [05 · Business workflows](05-business-workflows.md)                 | Accounts, purchases, renewals, assistant setup and deletion       |
| [06 · API reference](06-api-reference.md)                           | Private API, widget and important session-authenticated endpoints |
| [07 · Security and permissions](07-security-and-permissions.md)     | Authentication, action permissions and tenant isolation           |
| [08 · Development and deployment](08-development-and-deployment.md) | Configuration, initialization, testing and safe operations        |
| [09 · AI agent guidelines](09-ai-agent-guidelines.md)               | Rules for future Codex development sessions                       |
| [Visitor chat queue](visitor-chat-queue.md) | Queue admission, browser recovery and CPU capacity limits |
| [10 · Known issues](10-known-issues.md)                             | Verified limitations, deferred integrations and evidence gaps     |

## Diagrams

[Architecture](diagrams/architecture.md) · [Physical ER views](diagrams/er-diagram.md) · [Data flows](diagrams/data-flow.md) · [Sequences](diagrams/sequence-diagrams.md) · [Module dependencies](diagrams/module-dependencies.md) · [Lifecycle states](diagrams/state-diagrams.md).

## Evidence and maintenance

**Implemented** means an executable route/service/job exists; it does not imply production acceptance. **Partial** means a usable implementation has an explicit missing integration or qualification. **Planned** means no complete executable path is provided. **Unverified** means supporting evidence is insufficient.

Follow source links before changing behavior. Update the affected guide and diagram together. Database metadata was read without exporting customer rows; all 39 repository migrations were applied locally and 76 tables were observed, including Laravel's migration repository. This is not a guarantee that another environment has the same schema.

Shared operational instructions remain in the [workspace runbook](../../../docs/manual-local-environment.md) and [deployment guides](../../../docs/production-deployment.md). [Historical progress](../../../docs/implementation/progress.md), [billing verification](../../../docs/billing/implementation.md) and [acceptance records](../../../docs/acceptance/platform.md) retain dated evidence rather than define current behavior. The [workspace documentation index](../../../docs/README.md) links these resources.

No application code, configuration, migrations, seed data, or runtime services are changed by this documentation task.

## Documentation validation and change report

Completed 17 November 2026:

- Rendered all **27 Mermaid diagrams** locally and reviewed their layouts; generated SVG/preview artifacts remain outside the repository.
- Checked local Markdown link targets and heading anchors across **93 Markdown files** with no unresolved links.
- Reconciled **39 migrations**, **76 physical tables** and **146 foreign-key constraints**; the ER appendix also lists additional unique keys. Schema access was read-only and exported no customer rows.
- Compared file hashes against the starting working tree: this task changes Markdown only. Existing uncommitted application changes were preserved. No migrations, seed/reset, runtime rollout, payment action, commit or push was performed.
- Application regression suites were not rerun for this documentation-only change. Prior acceptance records retain their original dates and scope.

**Created:** the 17 guides/diagram files indexed above, plus the [preserved project-guide snapshot](../../../docs/archive/2026-11-17/project-guide.md). **Deleted:** none. **Updated:** 34 existing Markdown files, listed below. Of those, 21 duplicate entry points were consolidated into compatibility links.

| Consolidated compatibility entry                                                                  | Canonical content                                                |
| ------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| [docs/project-guide.md](../../../docs/project-guide.md)                                           | [README.md](README.md)                                           |
| [docs/api-reference.md](../../../docs/api-reference.md)                                           | [06-api-reference.md](06-api-reference.md)                       |
| [docs/api/api-reference.md](../../../docs/api/api-reference.md)                                   | [06-api-reference.md](06-api-reference.md)                       |
| [docs/application.md](../../../docs/application.md)                                               | [02-system-architecture.md](02-system-architecture.md)           |
| [docs/architecture.md](../../../docs/architecture.md)                                             | [02-system-architecture.md](02-system-architecture.md)           |
| [docs/database-design.md](../../../docs/database-design.md)                                       | [03-database-design.md](03-database-design.md)                   |
| [docs/architecture/database-erd.md](../../../docs/architecture/database-erd.md)                   | [diagrams/er-diagram.md](diagrams/er-diagram.md)                 |
| [docs/architecture/modules.md](../../../docs/architecture/modules.md)                             | [04-modules-and-features.md](04-modules-and-features.md)         |
| [docs/architecture/tenant-isolation.md](../../../docs/architecture/tenant-isolation.md)           | [07-security-and-permissions.md](07-security-and-permissions.md) |
| [docs/architecture/authorization.md](../../../docs/architecture/authorization.md)                 | [07-security-and-permissions.md](07-security-and-permissions.md) |
| [docs/access-control.md](../../../docs/access-control.md)                                         | [07-security-and-permissions.md](07-security-and-permissions.md) |
| [docs/account-workspaces.md](../../../docs/account-workspaces.md)                                 | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/platform-guide.md](../../../docs/platform-guide.md)                                         | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/saas-modules.md](../../../docs/saas-modules.md)                                             | [04-modules-and-features.md](04-modules-and-features.md)         |
| [docs/subscription-system.md](../../../docs/subscription-system.md)                               | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/security.md](../../../docs/security.md)                                                     | [07-security-and-permissions.md](07-security-and-permissions.md) |
| [docs/business/organization-registration.md](../../../docs/business/organization-registration.md) | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/business/payment-approval.md](../../../docs/business/payment-approval.md)                   | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/business/promotions.md](../../../docs/business/promotions.md)                               | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/business/subscription-plans.md](../../../docs/business/subscription-plans.md)               | [05-business-workflows.md](05-business-workflows.md)             |
| [docs/business/trials.md](../../../docs/business/trials.md)                                       | [05-business-workflows.md](05-business-workflows.md)             |

Other updated navigation, specialist, operational or historical-context documents:

- [README.md](../../../README.md)
- [applications/itechorbit-cloud/app/README.md](../app/README.md)
- [docs/README.md](../../../docs/README.md)
- [docs/ai-chatbot.md](../../../docs/ai-chatbot.md)
- [docs/ai-local-setup.md](../../../docs/ai-local-setup.md)
- [docs/ai-rag-architecture.md](../../../docs/ai-rag-architecture.md)
- [docs/architecture/overview.md](../../../docs/architecture/overview.md)
- [docs/billing/implementation.md](../../../docs/billing/implementation.md)
- [docs/business/website-claims.md](../../../docs/business/website-claims.md)
- [docs/cleanup.md](../../../docs/cleanup.md)
- [docs/implementation/decisions.md](../../../docs/implementation/decisions.md)
- [docs/phase-status.md](../../../docs/phase-status.md)
- [docs/production-deployment.md](../../../docs/production-deployment.md)

The former project guide's dated measurements remain in its snapshot. Specialized transport, website-claim and deployment procedures remain linked rather than being silently deleted. See [Known issues](10-known-issues.md) for unavailable integrations and remaining technical qualification.

Current review: [production readiness improvements and verification](production-readiness-review.md), [dependency security triage](dependency-security-triage.md).
