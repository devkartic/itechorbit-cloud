<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\Ownership;
use App\Domain\Websites\WebsiteClaimTransfers;
use App\Models\WebsiteClaim;
use App\Models\WebsiteClaimTransfer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteClaimController extends Controller
{
    public function index(Request $request): Response
    {
        $org = $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
        if ($org) {
            abort_unless(app(Ownership::class)->owner($org, $request->user()), 403);
        } else {
            Gate::authorize('platform.websites.claims.review');
        }
        $transfers = WebsiteClaimTransfer::query()->when($org, fn ($q) => $q->where(fn ($q) => $q->where('from_organization_id', $org->id)->orWhere('to_organization_id', $org->id)
            ->orWhereIn('hostname', WebsiteClaim::where('status', 'conflict')->whereJsonContains('legacy_websites', ['organization_id' => $org->id])->select('hostname'))))
            ->latest()->paginate(20)->withQueryString()->through(fn ($t) => [...$t->only('id', 'hostname', 'status', 'review_after', 'expires_at'),
                'outgoing' => $org && $t->to_organization_id === $org->id,
                'incumbent' => $org && $t->from_organization_id === $org->id]);

        return Inertia::render('WebsiteClaims', ['organization' => $org?->only('id', 'name'), 'transfers' => $transfers,
            'conflicts' => $org ? [] : WebsiteClaim::where('status', 'conflict')->limit(100)->get(['hostname', 'legacy_websites'])]);
    }

    public function store(Request $request, WebsiteClaimTransfers $transfers): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $site = $org->websites()->findOrFail($request->route('website'));
        $transfers->request($org, $request->user(), $site);

        return back()->with('status', 'Ownership transfer requested. The incumbent was notified; fresh proof and approval are required before access can change.');
    }

    public function decide(Request $request, WebsiteClaimTransfers $transfers): RedirectResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,dispute,reject,resolve,cancel', 'reason' => 'required|string|min:10|max:500']);
        if ($request->route('organization')) {
            $org = OrganizationController::authorized($request, (string) $request->route('organization'));
            abort_unless(app(Ownership::class)->owner($org, $request->user()), 403);
            $t = WebsiteClaimTransfer::findOrFail($request->route('transfer'));
            $legacy = WebsiteClaim::whereKey($t->hostname)->where('status', 'conflict')->whereJsonContains('legacy_websites', ['organization_id' => $org->id])->exists();
            abort_unless($t->from_organization_id === $org->id || $t->to_organization_id === $org->id || $legacy, 404);
            // Tenant routes only exercise this organization's owner authority.
            abort_if($data['decision'] === 'resolve', 403);
            if (in_array($data['decision'], ['approve', 'reject'], true)) {
                abort_unless($t->from_organization_id === $org->id, 403);
            }
            if ($data['decision'] === 'cancel') {
                abort_unless($t->to_organization_id === $org->id, 403);
            }
        } else {
            Gate::authorize('platform.websites.claims.review');
        }
        $transfers->decide($request->user(), (string) $request->route('transfer'), $data['decision'], $data['reason']);

        return back()->with('status', 'Ownership request decision recorded. Subscription, knowledge and billing records were not transferred.');
    }
}
