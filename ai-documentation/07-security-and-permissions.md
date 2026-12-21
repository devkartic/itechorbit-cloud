# Security and permissions

## Authentication and account protections

Fortify handles registration, session login, verification, reset links and authenticator enrollment/challenge. Password rules are configured centrally; recovery codes are single use. `ActiveAccount` checks active status and the session authentication version. Protected dashboard operations require verified email; Cloud-role administration also requires confirmed MFA. A narrowly scoped development bypass exists in [app/Support/LocalMfaBypass.php](../app/app/Support/LocalMfaBypass.php) and must not be generalized or represented as production recovery.

Password confirmation protects sensitive forms/actions. The web middleware stack supplies CSRF and security headers. Email changes invalidate verification; password reset does not remove MFA. Never log reset links, invitation tokens, recovery codes or queue notification payloads.

Sources: [app/Providers/FortifyServiceProvider.php](../app/app/Providers/FortifyServiceProvider.php), [app/Http/Middleware/](../app/app/Http/Middleware/), [app/Http/Controllers/ProfileController.php](../app/app/Http/Controllers/ProfileController.php), [config/fortify.php](../app/config/fortify.php).

## Effective authorization

| Layer               | Enforcement                                                                                    |
| ------------------- | ---------------------------------------------------------------------------------------------- |
| Platform role       | `users.platform_role_id` → unarchived `access_roles` → relational permission/delegation pivots |
| Organization role   | Active `organization_user` membership → tenant-owned unarchived role → action permissions      |
| Platform ceiling    | Organization allowed-permission set restricts tenant actions                                   |
| Product access      | Active website contract, effective feature values, current proof and applicable allowance      |
| Resource ownership  | Tenant-scoped lookups and composite foreign keys; arbitrary client tenant IDs are not trusted  |
| Sensitive operation | Explicit policy/gate plus MFA/password confirmation where required                             |

[app/Services/Access.php](../app/app/Services/Access.php) combines these checks; [app/Access/Catalog.php](../app/app/Access/Catalog.php) defines actions and compatibility aliases. `platform.plan.manage` and `platform.plans.manage` map to the same capability without granting payment or user administration. Default Cloud Admin grants include `platform.view`, `platform.plan.manage`, `platform.subscriptions.manage`, `platform.organizations.manage` and the legacy `platform.organization-roles.manage`; later-added actions are not implied. Role rank, delegation budgets and protected-role/self/last-owner safeguards prevent privilege escalation. A visible sidebar button is never authorization.

Super Admin has platform authority, but it does not silently grant access to private knowledge/conversations. Private inspection needs actual membership or owner-approved support for `knowledge.view`/`conversations.view`. Support sessions are read-only, scoped, MFA-protected, expiring and revocable; reads are audited and they do not create membership, delegation authority or preview inference permission. Invitation-token acceptance proves only its exact destination email; pending invitation metadata and tokens are not exposed in shared page props.

## Tenant and website isolation

- Resolve organization from the authorized dashboard route, validated API key or validated widget session. `TenantContext` is a job helper, not a global SQL tenant scope.
- Scope SQL records by organization and assistant/website. Never select an untrusted ID globally and assume its parent is authorized.
- Qdrant queries carry server-derived organization/assistant/revision filters. Validate returned point identities, active SQL revisions, chunk hashes and current exact-origin eligibility before prompting and again before delivery.
- Website keys cannot access another website in the same organization. Ambiguous legacy unbound keys in multi-website organizations fail closed.
- No organization-wide combined answer corpus exists. Website A's assistant never borrows Website B's content, including within one organization.

Key enforcement: [app/Http/Middleware/AuthenticateApiKey.php](../app/app/Http/Middleware/AuthenticateApiKey.php), [app/AI/Ingestion/AuthorizedKnowledge.php](../app/app/AI/Ingestion/AuthorizedKnowledge.php), [app/AI/Rag/WebsiteKnowledge.php](../app/app/AI/Rag/WebsiteKnowledge.php), [app/AI/Rag/PreviewAccess.php](../app/app/AI/Rag/PreviewAccess.php), [app/AI/Rag/WidgetAccess.php](../app/app/AI/Rag/WidgetAccess.php).

## Public fetch and AI safeguards

Public fetching validates DNS/public IP ranges, pins the destination while verifying TLS, and rejects unsafe schemes, credentials, custom ports and off-origin requests. Redirects/robots/sitemaps are handled under explicit bounded policy; XML entity/network loading is rejected. Application SSRF checks do not replace host egress restrictions.

Only eligible public website content is used for answers; no Google indexing requirement exists. Model output cannot choose tenant filters, tools or authoritative reference URLs. Structured citations, literal-detail checks and a separate grounding check reduce unsupported answers but are not a mathematical accuracy guarantee.

The public widget uses exact-origin CORS, short-lived hashed capabilities, rate limits and subscription quotas. Browser Origin can be spoofed by non-browser clients; it is not identity proof. Private API credentials must remain on a trusted server.

## Secrets, retention and audit

Cloud uses independent secret mounts and an independent `APP_KEY`; do not reuse the existing website's credentials. Completion questions/responses have encrypted casts; evidence IDs and diagnostic fields are not equivalent to whole-record encryption. Backups require restricted storage and off-host key custody.

Audit events and financial records preserve accountability, but a privileged SQL operator can still alter application-managed records. Disabling history display does not erase replay data. Production retention/deletion/export policies and public abuse qualification remain open; see [known issues](10-known-issues.md).

Verification suites include `AccessControlTest`, `EffectiveAccessTest`, `PlatformAcceptanceTest`, `PrivilegedSecurityTest`, `VerificationAccessTest`, `CrawlerSecurityTest`, `RagCompletionsTest`, and native concurrency tests in [tests/Feature/](../app/tests/Feature/). A test matrix is evidence within its tested boundary, not “100% secure” certification.
