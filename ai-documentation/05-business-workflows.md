# Business workflows

[Sequence diagrams](diagrams/sequence-diagrams.md) show interactions; [state diagrams](diagrams/state-diagrams.md) distinguish persistent states from action guards.

## Account and organization

1. Fortify validates name/email/password and creates the account without organization or platform privileges. Verification mail uses the configured Laravel mailer and queue.
2. The signed verification flow confirms email ownership. Before this, business mutations are blocked; limited account/security and browsing routes remain available. Verification also promotes preserved legacy drafts to ready without activating services.
3. A verified user creates an organization through `Onboarding`; normalized names are unique per owner, including reserved inactive names. The creator receives the organization's owner membership, not a new platform role.
4. Organization context comes from the route. Invitations grant only the accepted scope; ownership transfer requires an existing active verified recipient, acceptance and current owner authority. On acceptance, the initiator becomes organization admin and existing organization API keys are revoked.

Sources: [app/Actions/Fortify/CreateNewUser.php](../app/app/Actions/Fortify/CreateNewUser.php), [app/Domain/Organizations/Onboarding.php](../app/app/Domain/Organizations/Onboarding.php), [app/Domain/Organizations/Ownership.php](../app/app/Domain/Organizations/Ownership.php), [app/Services/AccessInvitations.php](../app/app/Services/AccessInvitations.php).

Customer MFA is optional; Cloud-role administration requires confirmed enrollment. Recovery codes are private one-use codes, not emailed. The sign-in challenge offers authenticator/recovery modes; its protected cancellation POST clears the pending identity and returns to login without disabling MFA. Password reset preserves MFA and invalidates older sessions through the account authentication version. Operator MFA recovery requires independent identity verification, an audit reason and explicit application; see [operations](08-development-and-deployment.md).

## Website registration and verification

Register a readable website name and exact HTTPS origin. Organization-level name/host checks prevent duplicates; separate organizations may have competing unverified drafts. Create a website-specific challenge and publish either `itechorbit-site-verification` in the homepage head or the exact token-specific root text file. Existing Google/Bing verification tags are untouched.

`WebsiteOwnership` fetches proof through a pinned public HTTPS transport. A successful current claim receives a 24-hour lease; initial challenges last 48 hours. Keep the proof published for scheduled checks. Verification does not crawl content, purchase a product or activate the assistant automatically.

Global claims are unique by canonical hostname, not registrable domain. `www.example.com` does not authorize `example.com`. Claim transfers require new target proof and owner consent or the guarded dispute/review process. Defaults are in [config/website-claims.php](../app/config/website-claims.php); detailed recovery rules remain in the [claims runbook](../../../docs/business/website-claims.md).

## Trial and first purchase

Select a website before starting a trial or purchase from Subscription & billing. Each website has separate ownership, allowances and keys.

- Eligible Standard trial defaults: seven days, 100 total responses, 10 indexed pages, API access disabled. Eligibility checks existing ownership/trial history and retained deletion fingerprints; this is not a universal cross-organization anti-abuse guarantee.
- A paid request freezes plan-version terms, currency, interval and quote into a purchase/invoice. Evidence upload moves it to review; it does not establish payment.
- A reviewer with payment verification authority checks a trusted external transaction, exact amount/currency and unused transaction identity. Approval additionally requires subscription management authority and settles the invoice under locks.
- A complimentary grant is a separate authorized audited path, not a fabricated payment. Trials expire without automatic organization deletion.

Fresh defaults from [app/Domain/Plans/ProductCatalog.php](../app/app/Domain/Plans/ProductCatalog.php):

| Plan     | Monthly USD | Responses | Indexed pages |
| -------- | ----------: | --------: | ------------: |
| Standard |       $5.00 |     1,000 |            50 |
| Business |       $8.00 |     2,000 |           100 |
| Pro      |      $10.00 |     3,000 |           150 |

These are initialization defaults, not a live database price list. Each includes one website/assistant. Existing customization is preserved. Yearly billing requires an explicitly published yearly price; no default annual discount is inferred.

## Promotions and administrative onboarding

Promotions support one percentage or fixed-currency discount per purchase, bounded by campaign dates, plan/organization eligibility and locked total/per-organization redemption limits. Redemption survives retries and is released on eligible cancellation/rejection/expiry. Recurring campaigns freeze their terms into `subscription_discounts`; eligible renewal/reactivation applies them until their end date without redeeming again. Existing discount terms do not automatically apply to immediate plan changes. See [Promotions](../app/app/Domain/Promotions/Promotions.php) and [Discounts](../app/app/Domain/Billing/Discounts.php).

Cloud administrators with the required actions can create an organization and owner invitation with an optional intended plan; this records `owner_invited`, queues mail and activates no product. Customers accept with their own account. Matching contact email does not merge organizations, overwrite a password or prove payment. See [RegistrationRequestController](../app/app/Http/Controllers/RegistrationRequestController.php).

## Renewal and plan changes

`Billing` supplies previews, frozen financial snapshots and settlement; `Renewals` reconciles periods. There is no separate upgrade engine.

- Eligible immediate monthly upgrades preserve the renewal date and add the prorated difference in responses. The quote is user-bound and valid until the earlier of 24 hours or period end; confirmation requires its server-side token and unchanged source contract.
- Reductions in allowances, lower same-interval prices and yearly-to-monthly changes are scheduled for renewal. Current prepaid entitlements remain intact; new coverage requires verified settlement.
- Future prepaid periods prevent an immediate revaluation. Missing historical discounted credit basis also blocks immediate change until reconciled. Negative payable amounts require a credit/refund policy and are rejected.
- Renewal reconciliation prepares invoices near expiry and activates settled future coverage. Unpaid paid subscriptions become `past_due`, then `suspended`; the default seven-day grace preserves dashboard/payment access, **not unpaid AI use**. Non-paid access expires.
- Cancellation generally takes effect at period end; resume/cancel-change controls are guarded. Manual suspension is independent from paid-through dates.

See [app/Domain/Billing/Billing.php](../app/app/Domain/Billing/Billing.php), [app/Domain/Billing/Renewals.php](../app/app/Domain/Billing/Renewals.php), [app/Domain/Purchases/Purchases.php](../app/app/Domain/Purchases/Purchases.php). Money entry uses ordinary currency units; settlement/storage use integer minor units.

## Activate and operate the AI Assistant

1. Obtain trial/paid/granted access and current website proof.
2. Create the website assistant and obtain its required Cloud approval before indexing/preview. New drafts set `requires_admin_approval=true`; `Subscriptions::forBot` enforces this independently of paid access. Then request synchronization in Studio. The crawler follows allowed public same-origin pages, robots/noindex rules and configured exclusions; Google indexing is not required.
3. Review coverage and indexing separately. A page-limit/frontier cap produces a partial crawl; 100% indexing of saved pages is not 100% coverage of the website. Progress is an estimate over a changing discovery set, not a guaranteed monotonic percentage. Follow the coverage warning and contact a Cloud administrator about plan capacity; the crawler also has a 200-page safety ceiling.
4. Test replies from eligible indexed website text. Manual/FAQ/PDF management exists, but these source kinds do not expand the website-only answer corpus.
5. Confirm approval remains valid, publish when readiness permits, and embed the provided script on the exact verified origin. Approval, publication, proof, subscription and quota are separate checks; one does not imply the others.
6. A question reserves a response unit, retrieves authorized SQL-backed evidence, generates/verifies a grounded answer, then rechecks caller/evidence/access before settlement. Supported answers consume one unit; unsupported replies/failures release it. Exact completed retries avoid another generation/charge.
7. Text answers appear first. References open original public pages; old stored URLs are projected safely when read without rewriting history. Stored conversation history is not sent as multi-turn context.

Sources: [app/AI/Rag/CompletionService.php](../app/app/AI/Rag/CompletionService.php), [app/AI/Rag/WebsiteReferences.php](../app/app/AI/Rag/WebsiteReferences.php), [app/AI/Rag/WidgetAccess.php](../app/app/AI/Rag/WidgetAccess.php), [app/AI/Crawling/WebsiteSyncProgress.php](../app/app/AI/Crawling/WebsiteSyncProgress.php).

## Website deletion and notifications

Deletion requires the exact website URL and current delete permission. Scoped assistant data is removed transactionally; SQL foreign keys remain enabled. Commercial history is detached/retained, the claim remains reserved, and durable tasks retry file/vector cleanup. Re-registering does not silently recover an old subscription or a consumed trial.

Business transitions record audit/outbox events. The minute lifecycle task resolves recipients and dispatches delivery jobs; email is at least once. Check failed deliveries/jobs and configured mail transport rather than treating an HTTP success as inbox delivery.
