<?php

namespace App\Http\Controllers;

use App\AI\Rag\ChatbotReadiness;
use App\Domain\Notifications\Events;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Domain\Subscriptions\ProductAccess;
use App\Domain\Websites\WebsiteClaims;
use App\Http\Requests\ReviewPaymentRequest;
use App\Http\Requests\UpdatePlanRequest;
use App\Models\Chatbot;
use App\Models\EntitlementOverride;
use App\Models\Invoice;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionTrial;
use App\Models\TrialCampaign;
use App\Models\Website;
use App\Services\Access;
use App\Services\AssistantSetup;
use App\Services\Audit;
use App\Services\ProductWebsite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CommerceController extends Controller
{
    public function index(Request $request, ProductCatalog $catalog): Response
    {
        $org = $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
        if ($org) {
            Gate::authorize('subscriptions.view', $org);
        } else {
            Gate::authorize('platform.view');
        }
        $site = $org ? app(ProductWebsite::class)->selected($org) : null;
        $canReview = ! $org && Gate::allows('platform.payments.verify');
        $canGrant = ! $org && Gate::allows('platform.complimentary.grant');
        $purchases = PurchaseRequest::query()
            ->when($org, fn ($query) => $query->where('organization_id', $org->id))
            ->when($site, fn ($query) => $query->whereHas('ownership', fn ($ownership) => $ownership->where('website_id', $site->id)))
            ->when(($org && ! $site) || (! $org && ! $canReview), fn ($query) => $query->whereRaw('1=0'))
            ->with('submissions')->latest()->paginate(20)->withQueryString()
            ->through(fn (PurchaseRequest $purchase) => [
                ...$purchase->only('id', 'organization_id', 'state', 'total_minor', 'currency', 'review_reason', 'created_at', 'expires_at', 'intent', 'billing_snapshot'),
                'submissions' => $purchase->submissions->map(fn ($submission) => $submission->only('id', 'method', 'reference', 'evidence_path')),
            ]);
        $current = $org && $site ? Subscription::where('organization_id', $org->id)
            ->whereHas('ownership', fn ($ownership) => $ownership->where('website_id', $site->id))->with('plan')->first() : null;
        $usage = $org && $current && $current->current_period_id ? $org->usagePeriods()->where('subscription_period_id', $current->current_period_id)->where('starts_at', '<=', now())->where('ends_at', '>', now())->first() : null;
        $history = $org && $site && $current ? EntitlementOverride::where('organization_id', $org->id)
            ->where('subscription_period_id', $current->current_period_id)->with('feature')->latest()->limit(30)->get()
            ->map(fn ($override) => ['id' => $override->id, 'feature' => $override->feature->code, 'value' => $override->value, 'reason' => $override->reason, 'ends_at' => $override->ends_at, 'revoked_at' => $override->revoked_at]) : [];
        $trial = $org && $site ? SubscriptionTrial::where('organization_id', $org->id)
            ->whereIn('organization_product_id', $org->productsOwned()->where('website_id', $site->id)->select('id'))->first() : null;

        $campaign = TrialCampaign::where('code', 'standard-seven-day')->where('is_active', true)
            ->whereHas('plan', fn ($q) => $q->where('is_active', true))->first();
        $bot = $org && $site ? $org->chatbots()->where('website_id', $site->id)->first() : null;
        $verified = $site && app(WebsiteClaims::class)->current($site);
        $usedTrial = $org && $site && $campaign && DB::table('consumed_website_trials')->where('fingerprint', ProductAccess::trialIdentity($org->id, $campaign->plan->product_id, $site->origin))->exists();
        $hadCoverage = $org && $site && Subscription::where('organization_id', $org->id)->whereNotNull('period_start')
            ->whereHas('ownership', fn ($q) => $q->where('website_id', $site->id))->exists();

        return Inertia::render('Commerce', [
            'organization' => $org?->only('id', 'name'),
            'website' => $site?->only('id', 'name', 'origin'),
            'websites' => $org ? $org->websites()->orderBy('name')->get(['id', 'name', 'origin']) : [],
            'canRegisterWebsite' => $org && app(Access::class)->organization($request->user(), $org, 'websites.create'),
            'plans' => $catalog->listing($org !== null),
            'purchases' => $purchases,
            'openPurchase' => $org && $site ? PurchaseRequest::where('organization_id', $org->id)
                ->whereHas('ownership', fn ($q) => $q->where('website_id', $site->id))
                ->whereIn('state', ['pending_payment', 'pending_verification', 'under_review', 'information_required'])->latest()->first(['id', 'state']) : null,
            'subscription' => $current ? [...$current->only('id', 'billing_interval', 'paid_through', 'price_minor', 'currency', 'cancel_at_period_end', 'auto_renew', 'grace_ends_at', 'plan_id', 'plan_version_id', 'status', 'access_kind', 'period_start', 'period_end', 'limits'), 'plan_name' => $current->plan->name] : null,
            'pendingChatbotApprovals' => ! $org && Gate::allows('platform.subscriptions.manage') ? Chatbot::where('requires_admin_approval', true)->whereNull('admin_approved_at')->latest()->limit(50)->get(['id', 'name', 'organization_id']) : [],
            'pendingChange' => $current ? SubscriptionPlanChange::where('subscription_id', $current->id)->where('status', 'scheduled')->first() : null,
            'invoices' => Invoice::query()->when($org, fn ($q) => $q->where('organization_id', $org->id))
                ->when($org && $current, fn ($q) => $q->whereIn('purchase_request_id', PurchaseRequest::where('organization_product_id', $current->organization_product_id)->select('id')))
                ->when(($org && ! $current) || (! $org && ! $canReview), fn ($q) => $q->whereRaw('1=0'))->latest()->limit(50)->get(),
            'billingStats' => ! $org && $canReview ? [
                'states' => Subscription::selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
                'renewing_soon' => Subscription::where('access_kind', 'paid')->whereBetween('period_end', [now(), now()->addDays(7)])->count(),
                'settled_renewals' => PaymentTransaction::whereIn('purchase_request_id', PurchaseRequest::where('intent', 'renewal')->select('id'))->selectRaw('currency, SUM(amount_minor) AS amount_minor')->groupBy('currency')->get(),
            ] : null,
            'indexedUsage' => $org && $site ? (int) KnowledgeSource::where('organization_id', $org->id)->whereIn('chatbot_id', $org->chatbots()->where('website_id', $site->id)->select('id'))->where('enabled', true)->sum('indexed_units') : null,
            'usage' => $usage?->only('used', 'reserved', 'response_limit'),
            'entitlementHistory' => $history,
            'trial' => $trial?->only('state', 'starts_at', 'expires_at'),
            'trialOffer' => $campaign?->only('duration_days', 'responses_total', 'indexed_pages'),
            'trialEligible' => (bool) ($org && $site && $campaign && ! $trial && ! $usedTrial && ! $hadCoverage),
            'setup' => $org && $site ? [
                'verified' => (bool) $verified,
                'canVerify' => app(Access::class)->organization($request->user(), $org, 'websites.verify'),
                'canCreate' => app(Access::class)->organization($request->user(), $org, 'chatbots.create', $site->id),
                'canView' => app(Access::class)->organization($request->user(), $org, 'chatbots.view'),
                'botId' => $bot?->id,
                'approvalPending' => $bot && $bot->requires_admin_approval && ! $bot->admin_approved_at,
                'readiness' => $bot ? app(ChatbotReadiness::class)->inspect($org, $bot, app(Access::class)->organization($request->user(), $org, 'knowledge.view')) : null,
            ] : null,
            'canPurchase' => $org ? app(Access::class)->organization($request->user(), $org, 'subscriptions.manage') : false,
            'canManagePlans' => ! $org && Gate::allows('platform.plans.manage'),
            'canReview' => $canReview,
            'canGrant' => $canGrant,
            'organizations' => $canGrant ? Organization::orderBy('name')->get(['id', 'name']) : [],
            'grantWebsites' => $canGrant ? Website::orderBy('name')->get(['id', 'organization_id', 'name']) : [],
            'trialStats' => ! $org ? [
                'active' => SubscriptionTrial::where('state', 'active')->where('expires_at', '>', now())->count(),
                'expired' => SubscriptionTrial::where('expires_at', '<=', now())->whereNull('converted_at')->count(),
            ] : null,
        ]);
    }

    public function trial(Request $request, ProductAccess $access): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $data = $request->validate(['website_id' => 'required|ulid']);
        $trial = $access->trial($org, $request->user(), $data['website_id']);
        $days = (int) $trial->starts_at->diffInDays($trial->expires_at);
        $bot = $org->chatbots()->where('website_id', $data['website_id'])->first();
        $next = $bot ? app(AssistantSetup::class)->queueKnowledge($org, $bot->id, $request->user())
            : 'Create your AI Assistant next; website indexing will start automatically when requirements are met.';

        return redirect('/organizations/'.$org->id.'/billing?product_website='.$data['website_id'])
            ->with('status', 'Your '.$days.'-day trial is active. '.$next);
    }

    public function purchase(Request $request, Purchases $purchases): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $data = $request->validate(['website_id' => 'required|ulid', 'plan_id' => 'required|ulid', 'idempotency_key' => 'required|string|min:8|max:128', 'promotion' => 'nullable|string|max:40', 'billing_interval' => 'sometimes|in:monthly,yearly', 'intent' => 'sometimes|in:initial,renewal,change,reactivation', 'expected_total_minor' => 'required_if:intent,change|nullable|integer|min:0', 'quote_token' => 'nullable|string|size:64']);
        $purchases->request($org, $request->user(), Plan::findOrFail($data['plan_id']), $data['idempotency_key'], $data['promotion'] ?? null, $data['website_id'], $data['billing_interval'] ?? 'monthly', $data['intent'] ?? 'initial', isset($data['expected_total_minor']) ? (int) $data['expected_total_minor'] : null, $data['quote_token'] ?? null);

        return back()->with('status', 'Purchase request created; paid access awaits verified approval.');
    }

    public function cancelPurchase(Request $request, Purchases $purchases): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $purchases->cancel($org, $request->user(), (string) $request->route('purchase'));

        return back()->with('status', 'Purchase cancelled; quote history retained.');
    }

    public function subscriptionStatus(Request $request): RedirectResponse
    {
        Gate::authorize('platform.subscriptions.suspend');
        $data = $request->validate(['subscription_id' => 'nullable|ulid', 'active' => 'required|boolean', 'reason' => 'required|string|min:10|max:500']);
        $org = Organization::findOrFail($request->route('organization'));
        DB::transaction(function () use ($org, $request, $data): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $query = $org->subscriptions()->when($data['subscription_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->where('period_start', '<=', now())->where('period_end', '>', now())->whereIn('status', ['active', 'trialing', 'suspended'])->lockForUpdate();
            if ($query->count() !== 1) {
                throw ValidationException::withMessages(['subscription_id' => 'Select the exact website subscription to change.']);
            }
            $subscription = $query->firstOrFail();
            $subscription->update(['administratively_suspended' => ! $data['active'], 'status' => $data['active'] ? ($subscription->access_kind === 'trial' ? 'trialing' : 'active') : 'suspended']);
            Audit::record($request->user(), $org, 'subscription.state.changed', $subscription->id, ['active' => $data['active'], 'reason' => $data['reason']]);
            Events::record('subscription.'.($data['active'] ? 'reinstated' : 'suspended'), 'subscription-status:'.Str::ulid(), $org->id, $subscription->id);
        }, 3);

        return back()->with('status', 'Subscription access state updated without resetting quota.');
    }

    public function submit(Request $request, Purchases $purchases): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $purchase = PurchaseRequest::where('organization_id', $org->id)->findOrFail($request->route('purchase'));
        $zeroUpgrade = ($purchase->billing_snapshot['monthly_upgrade'] ?? false) && $purchase->total_minor === 0;
        $data = $zeroUpgrade ? [] : $request->validate(['method' => 'required|string|max:40', 'reference' => 'required|string|max:160', 'evidence' => 'nullable|file|mimes:png,jpg,jpeg,webp|max:2048']);
        $path = null;
        if ($request->hasFile('evidence')) {
            $file = $request->file('evidence');
            $size = getimagesize($file->getRealPath());
            if (! $size || $size[0] > 4096 || $size[1] > 4096) {
                abort(422, 'Evidence image dimensions exceed the limit.');
            }$path = $file->store('organizations/'.$org->id.'/payments', 'local');
        }
        try {
            $purchases->submit($org, $request->user(), $purchase->id, $data['method'] ?? '', $data['reference'] ?? '', $path);
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }

        if ($request->has('return_to')) {
            $base = '/organizations/'.$org->id.'/manage/purchases';
            $back = $request->query('return_to');
            if (! is_string($back) || ! str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, '\\') || parse_url($back, PHP_URL_PATH) !== $base || preg_match('/[\r\n]/', $back)) {
                $back = $base;
            }

            return redirect($back)->with('status', 'Payment evidence submitted for review.');
        }

        return back()->with('status', 'Payment evidence submitted for review.');
    }

    public function evidence(Request $request): BinaryFileResponse
    {
        Gate::authorize('platform.payments.verify');
        $purchase = PurchaseRequest::findOrFail($request->route('purchase'));
        $evidence = $purchase->submissions()->findOrFail($request->route('submission'));
        abort_unless($evidence->evidence_path && Storage::disk('local')->exists($evidence->evidence_path), 404);
        Audit::record($request->user(), $purchase->organization, 'payment.evidence.read', $evidence->id);

        return response()->file(Storage::disk('local')->path($evidence->evidence_path), ['Cache-Control' => 'no-store']);
    }

    public function review(ReviewPaymentRequest $request, Purchases $purchases): RedirectResponse
    {
        Gate::authorize('platform.payments.verify');
        $data = $request->validated();
        $purchases->review($request->user(), (string) $request->route('purchase'), $data['decision'], $data['reason'], $data['method'] ?? null, $data['external_identity'] ?? null, $request->amountMinor(), $data['currency'] ?? null);

        $back = $request->query('return_to');
        if (is_string($back) && str_starts_with($back, '/') && ! str_starts_with($back, '//') && ! str_contains($back, '\\') && in_array(parse_url($back, PHP_URL_PATH), ['/administration/manage/purchases', '/administration/manage/approvals'], true) && ! preg_match('/[\r\n]/', $back)) {
            return redirect($back)->with('status', 'Payment review recorded.');
        }

        return back()->with('status', 'Payment review recorded.');
    }

    public function plan(UpdatePlanRequest $request, ProductCatalog $catalog): RedirectResponse
    {
        $plan = Plan::findOrFail($request->route('plan'));
        $data = $request->validated();
        $price = $request->priceMinor();
        DB::transaction(function () use ($request, $catalog, $plan, $data, $price): void {
            $version = $catalog->publish($plan, ProductCatalog::defaults($data['monthly_responses'], $data['indexed_pages']), $price, $price === null ? null : $data['currency'], $request->yearlyPriceMinor());
            if ($data['is_purchasable'] && (! $data['is_active'] || $version->price_minor === null)) {
                throw ValidationException::withMessages(['is_purchasable' => 'Activate and price this plan before enabling purchases.']);
            }
            $plan->update(['is_active' => $data['is_active'], 'is_public' => $data['is_public'], 'is_purchasable' => $data['is_purchasable']]);
            Audit::record($request->user(), null, 'plan.version.published', $version->id);
        });

        return back()->with('status', 'Plan version published; current contracts preserved.');
    }

    public function complimentary(Request $request, Purchases $purchases): RedirectResponse
    {
        Gate::authorize('platform.complimentary.grant');
        $data = $request->validate(['organization_id' => 'required|ulid', 'website_id' => 'required|ulid', 'plan_id' => 'required|ulid', 'reason' => 'required|string|min:10|max:500']);
        $purchases->complimentary($request->user(), Organization::findOrFail($data['organization_id']), Plan::findOrFail($data['plan_id']), $data['reason'], $data['website_id']);

        return back()->with('status', 'Authorized complimentary period granted. No payment fabricated.');
    }
}
