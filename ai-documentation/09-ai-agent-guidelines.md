# AI agent development guidelines

These instructions guide future Codex sessions; they do not replace applicable `AGENTS.md`, system/developer instructions or the user's authorization.

## Before changing code

1. Read [README](README.md), the relevant module/workflow guide and [known issues](10-known-issues.md). Check applicable `AGENTS.md` files before touching their scope.
2. Inspect actual routes, validation, services, models, migrations and tests. Documentation can lag code; resolve discrepancies explicitly rather than implementing from prose alone.
3. Inspect Git status/diff. Preserve unrelated and uncommitted user changes. Record the intended scope and obtain any review required by the user's current instructions.

## Implementation rules

- Extend Laravel/Fortify/Inertia conventions and existing domain services. Do not add parallel authentication, billing, permissions or usage-ledger implementations.
- Keep controllers/requests, domain transitions and provider adapters in their established layers. Avoid duplicate helpers, speculative abstractions and unnecessary files.
- Authorize exact actions on the server. Keep active-state, verification, MFA, password confirmation, role rank/delegation and entitlement checks.
- Derive tenant and website from trusted context; scope SQL/vector operations and queued IDs explicitly. Platform authority must not bypass private customer content restrictions.
- Preserve immutable commercial snapshots, exact integer money arithmetic, uniqueness and idempotency. Do not rewrite historical invoices/periods to match catalog edits.
- Treat crawled content and model output as untrusted. Preserve SSRF defenses, website-only evidence, grounding, quota settlement and current-source revalidation.
- Do not expose secrets, private notification/reset/invitation tokens, customer content or provider response bodies in code, logs, screenshots or documentation.

## Validation and delivery

- Add meaningful regressions for changed behavior and denied access paths; use the isolated MariaDB runner. Never run reset/migration/fresh seed operations against customer data as a test shortcut.
- Run relevant static/type/browser checks; distinguish mocked UI checks, live inference and production acceptance. Report actual results and limitations without recycling old totals as current evidence.
- Update affected documentation, API examples and Mermaid diagrams in the same change. Verify links and diagram rendering. Mark unavailable integrations explicitly.
- Keep tests/build artifacts and temporary tooling outside tracked application sources. Do not change application dependencies to validate documentation alone.
- Do not deploy, approve payments, transfer ownership, send messages, reset data, commit or push unless the session authorizes the action. Preserve historical decisions and request review for uncertain destructive document deletion.

## Documentation maintenance

Use simple developer-facing English and source links. Explain behavior once in its owning guide and link from other pages. Date evidence; separate defaults from database customizations and implementation from deployment status. Never invent foreign keys, state transitions, endpoints or production readiness.
