# Production readiness review — 23 December 2026

## Implemented changes

- PHPStan model contracts now describe prefixed-table ULIDs, columns, cast values and timestamps. Corrected RAG history annotations describe the actual question/answer data; a scalar chatbot lookup removes an ambiguous model/collection union. No analysis suppressions were introduced.
- Visitor retention uses an indexed age query, 500-row batches, and a concurrent-update age recheck. An additive index migration and boundary/batch regression accompany the command.
- API admission compares incremented counters; approximate activity timestamps use a conditional write once per minute. Existing scopes, entitlements, tenant/website checks, error structures and 60/120 limits are preserved.
- Workspace membership pivot roles and widget source references load in batches. Website-claim reads retain their current authoritative checks; selected-site workspace reads are already site-scoped.
- Management query filtering is extracted into `App\Management\ManagementFilters`; authorization and response contracts remain in their existing locations.
- A report-only CSP establishes an observable policy without blocking existing integrations. It requires browser qualification before enforcement; no collector is configured.
- Composer and Vite dependencies were updated within existing constraints, with no existing Composer package major-version changes. Both audits now report zero known advisories.

## Reviewed areas retained deliberately

Management lists already support validated pagination (25/50/100). The shared SearchSelect already provides search and keyboard interaction. Selector payloads for organization/member administration can still grow with account size; converting them to remote paginated lookups is a future UI/API design change, not silently truncating available choices. Existing payload contracts are preserved. No claim of unlimited scale is made.

The existing authentication, permissions, organization/website ownership, prepaid billing, ingestion and queue implementations are covered by the regression suite; passing tests are not a complete independent penetration test. Queue retry windows exceed configured worker timeouts; monitoring and production workload measurements remain operational requirements.

Existing architecture, modules, business workflows, API reference, security guidance, setup and troubleshooting documents are retained. Their Mermaid architecture, ER, flow and sequence diagrams remain available under `diagrams/`. Local Markdown links were checked with no broken targets. No files were verified obsolete, so none were removed.

## Validation

Final evidence: the full isolated MariaDB suite passed **568 tests / 6,377 assertions** after dependency updates. A separate affected-workflow run passed 107 of 108 tests; the one failure was a newly added fixture comparing microsecond expectations with whole-second MariaDB timestamps. After correcting that fixture, the four final timestamp/CSP/rate-boundary/retention regressions passed **4 tests / 19 assertions**. No application fix was needed for that fixture failure. Static analysis, full Pint, Composer validation, TypeScript and asset builds pass. Composer/npm audit counts are zero. Four widget desktop/mobile tests, two login accessibility tests (labels, keyboard password toggle, no horizontal overflow), and the desktop/mobile feedback/navigation fixture pass. An isolated Redis test returned counts 1–32 under 32 concurrent increments, admitting exactly eight at limit eight; it cleaned up only its random temporary key.

The full MariaDB suite and the separate final affected-workflow/regression runs use fresh random schemas/users through the existing guarded runner. These never target business schemas. No production migrations, configuration changes, commits, pushes or deployments belong to this review.

## Remaining qualification

- Review and apply the additive index during a separately approved deployment; measure index creation impact on the production table.
- Enforce CSP only after browser/integration qualification; provision reporting if required.
- Measure production load, backups/restore, monitoring delivery and live-model throughput separately. Chromium desktop/mobile fixtures do not establish Safari/Firefox compatibility or actual device/network behavior.
- Plan remote selector pagination if measured organization/member payload sizes require it; preserve authorization and selected-value resolution.
- Update the locally managed Composer CLI separately; application dependency updates do not replace the host tool.

```mermaid
flowchart LR
    Request[API request] --> Auth[Key scopes and tenant entitlements]
    Auth --> Counter[Redis increment and admission]
    Counter --> Work[Scoped workflow and queued work]
    Work --> Payload[Temporary visitor payload]
    Payload --> Cleanup[Hourly indexed batch retention]
    Work --> Evidence[Tests analysis and dependency audit]
    Evidence --> Review[Review before production rollout]
```
