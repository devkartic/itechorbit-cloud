# Development and deployment

## Configuration and prerequisites

Use PHP compatible with Composer, Composer, Node >=22.12 and Docker. Follow the [local environment runbook](../../../docs/manual-local-environment.md) for hostnames, independent secrets, infrastructure and loopback ports. The existing public iTechOrbit site is outside Cloud deployment scope.

Docker Compose loads workspace `environments/development/.env` plus infrastructure/application image pins. Runtime Compose definitions pass selected variables and secret-file paths into Laravel. The application `.env.example` is an optional host-execution template; a local application `.env` is not required or copied into release images. Changing an environment value requires recreating affected containers, not merely editing a file or clearing a browser cache.

| Configuration                                      | Authoritative location                                                                                                                          |
| -------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Hosts, ports, selected images and mail settings    | [workspace environment examples](../../../environments/development/.env.example) and [runtime Compose](../docker/runtime.compose.yaml)          |
| AI provider URLs/models, collection and dimensions | [config/ai.php](../app/config/ai.php), [AI runtime Compose](../docker/ai-runtime.compose.yaml)                                                  |
| Payment grace/reminders                            | [config/billing.php](../app/config/billing.php)                                                                                                 |
| Website proof/claim timing                         | [config/website-claims.php](../app/config/website-claims.php)                                                                                   |
| Queues, mail, sessions and secret resolution       | [config/queue.php](../app/config/queue.php), [config/mail.php](../app/config/mail.php), [app/Support/Secret.php](../app/app/Support/Secret.php) |

AI and crawling default off in application configuration. The default launcher being enabled does not imply models, proof, indexing or access are ready. Set provider models/dimensions/collection explicitly; provision compatible models/index separately. Chat retention defaults to 120 seconds; embedding calls use zero retention. Do not copy obsolete guide values into `.env`.

Mail uses Laravel's configured mailer and sender. For Mailtrap SMTP, verification/reset/business mail goes to the inbox associated with the configured account credentials; these are not automatically messages to a real recipient's external mailbox. Check queue/failed jobs and the chosen capture inbox without printing credentials.

## Initialization

From the workspace root, after infrastructure/secrets exist:

```sh
python3 scripts/maintenance/local-compose.py web artisan migrate:status
python3 scripts/maintenance/local-compose.py web migrate
python3 scripts/maintenance/local-compose.py web artisan cloud:initialize
python3 scripts/maintenance/local-compose.py web artisan cloud:check-initialization
python3 scripts/maintenance/health.py
```

These are operational instructions, not commands executed by this documentation task. Review/backup/rehearse migrations before applying them to populated environments.

`DatabaseSeeder` → `ApplicationDefaultsSeeder` creates permissions, API scopes, platform roles, menus and catalog defaults. `CatalogSeeder` creates the AI Assistant product/plans and trial campaign. `cloud:initialize` then supplies environment-appropriate bootstrap administrators through `CloudInitializationSeeder`. Existing accounts, credentials and catalog customizations are preserved. Development account provisioning is restricted to local/development/testing; non-development bootstrap uses the configured password requirement. Never publish actual seeded credentials in documentation.

Reset is separate and destructive. Do not use `migrate:fresh`, `db:wipe` or truncate as routine setup; read [app/Console/Commands/ResetCloud.php](../app/app/Console/Commands/ResetCloud.php) and the runbook before any separately authorized reset.

## Development checks

```sh
# Workspace root
python3 scripts/maintenance/validate-workspace.py
python3 -m unittest discover -s tests
bash scripts/maintenance/check-application.sh
```

The application check covers dependency validation, Pint, PHPStan, isolated MariaDB tests, TypeScript, formatting and builds. The supported test runner creates a fresh random schema/account, refuses the business database and locks the account afterward. Never run a generic database-mutating test against the development business schema.

From `applications/itechorbit-cloud/app`:

```sh
composer test
npm run typecheck
npm run build
npm run test:browser -- assistant-studio-preview.spec.ts assistant-widget-references.spec.ts
```

Preview browser specs intercept synthetic responses; other browser suites need separately provisioned private synthetic fixtures. Playwright uses Chromium desktop/mobile emulation; this is not cross-engine certification. Build outputs/cache are generated artifacts, not application source changes.

For a separately authorized live-model check, use [the evaluation utility](../../../scripts/maintenance/evaluate-assistant.py) with a verified organization member and matching dataset. It checks preview authorization, serializes inference and does not settle response units; it still uses shared local model capacity. Do not present mocked tests as live model quality evidence.

## Jobs and operations

Redis/database asynchronous queues are required for indexing; sync/deferred execution is rejected. Keep worker timeout, lease, stop grace and queue retry timing compatible. See [architecture](02-system-architecture.md#jobs-and-scheduler) for jobs and schedules.

| Symptom                 | Inspect first                                                                                         |
| ----------------------- | ----------------------------------------------------------------------------------------------------- |
| Missing mail            | Actual runtime mailer, account inbox, worker and failed jobs                                          |
| Denied administration   | Verified email, confirmed MFA, active account and exact role grants                                   |
| Assistant has no answer | Website selection/claim, subscription, ready current revisions, coverage, model/index identity        |
| Crawl incomplete        | Page safety/plan limit, exclusions, robots/noindex, failed URLs and queue progress                    |
| Stuck billing           | Purchase state, quote expiry, trusted amount/currency, existing open request and contract constraints |

Operator MFA recovery has a dry-run form: `php artisan cloud:reset-mfa EMAIL`. Applying it requires independent identity verification, a reason and explicit `--apply`; it invalidates sessions and requires Cloud-role reenrollment. This is not an emailed MFA bypass.

## Build, release and recovery

Use [release tools](../../../scripts/deploy/README.md) and [production preparation](../../../docs/production-deployment.md). Local sequence:

1. Complete checks and record protected data/service baselines. Build using `python3 scripts/deploy/build-local.py --apply`; only stable PHP/web development tags are reused.
2. Review immutable image IDs in the private build manifest. `local-release.py --php-image IMAGE_ID --web-image IMAGE_ID` previews; `--apply` updates only Cloud web/PHP/worker/scheduler images. It does not run migrations or deploy production.
3. Verify health, served assets, protected data and unrelated containers before cleanup. Preview `clean-local-images.py`, then apply only within its guarded scope.
4. The selected local cleanup policy retains only the current image pair. Older saved digests may no longer exist; rollback requires rebuilding earlier compatible source. Schema/financial recovery can require forward repair instead of old writers.

`prepare-release.py --commit FULL_COMMIT` prepares an exact clean source release, not a production deployment. Production requires separate TLS/DNS/ingress, firewall/egress, secrets, image provenance, monitoring, load/restore/failure rehearsal and explicit approval. Shared [backup/recovery instructions](../../../docs/deployment/backup-recovery.md) remain authoritative for operational steps.


## Visitor chat deployment and verification

Follow the [visitor queue runbook](visitor-chat-queue.md) for the dedicated Redis worker, first-install migration, feature flag, timing constraints, and current limitations. The local release helper above remains a local tool; the December production patch used the existing VPS Compose project with saved rollback configuration and immutable image references. This does not turn the local helper into production automation.

After changing widget code, run `npm run typecheck`, `npm run build`, and the `assistant-widget-references.spec.ts` browser regression on desktop/mobile. That spec simulates interrupted submission and polling and verifies idempotency-key reuse. Run the supported isolated MariaDB suite for queue/controller/job changes; never target the business schema. If a workspace test runner still references the former `applications/cloud-platform/app` directory, reconcile it with the current `applications/itechorbit-cloud/app` checkout before running it; do not bypass its isolated-schema safeguards.

Verify the served widget hash, application/worker health, exact-origin browser policy, and two independent visitor sessions after rollout. Record whether answers are supported or fallback responses and distinguish queue acceptance from successful generation. Builds, a healthy container, or a two-session API test do not certify higher visitor capacity. Browser fetch failures and provider timeouts require separate investigation.


## Reliability maintenance (23 December 2026)

`cloud:prune-visitor-requests` performs the existing hourly retention policy in 500-row batches using a fixed one-hour `updated_at` cutoff, rechecked at deletion. Migration `2026_12_23_000001_index_visitor_request_retention` adds `(updated_at, id)`. Review index creation against production table size before the normal deployment migration step; no production migration was run by this review.

API activity timestamps are approximate to one minute to reduce row writes. Rate-limit admission uses incremented counts; Redis concurrency verification covered isolated temporary counters, not end-to-end production load. API error structures and limits remain unchanged.

CSP starts in `Content-Security-Policy-Report-Only`. Violations appear in browser diagnostics; there is no remote report collector. Qualify dashboard, public widget, development HMR, and external integrations before enforcing it. Existing response security headers remain active.

See [review and verification](production-readiness-review.md) for test evidence and deliberately unmodified contracts.
