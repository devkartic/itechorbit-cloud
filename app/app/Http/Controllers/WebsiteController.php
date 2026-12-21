<?php

namespace App\Http\Controllers;

use App\AI\Crawling\RequestWebsiteSync;
use App\AI\Crawling\WebsiteOwnership;
use App\Domain\Organizations\Ownership;
use App\Domain\Websites\WebsiteClaims;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteController extends Controller
{
    public function show(Request $request, string $organization, string $website, WebsiteOwnership $ownership): Response
    {
        $tenant = OrganizationController::authorized($request, $organization, 'websites.verify');
        $site = $tenant->websites()->whereKey($website)->firstOrFail();

        return Inertia::render('WebsiteVerification', ['organization' => $tenant->only('id', 'name'),
            'website' => $site->only('id', 'name', 'origin'), 'proof' => $ownership->instructions($site),
            'verified' => app(WebsiteClaims::class)->current($site),
            'claimStatus' => app(WebsiteClaims::class)->status($site),
            'challengeExpiresAt' => $site->verification_challenge_expires_at, 'proofExpiresAt' => $site->claim_proof_expires_at,
            'canRequestTransfer' => app(Ownership::class)->owner($tenant, $request->user())]);
    }

    public function download(Request $request, string $organization, string $website, WebsiteOwnership $ownership): \Illuminate\Http\Response
    {
        $tenant = OrganizationController::authorized($request, $organization, 'websites.verify');
        $site = $tenant->websites()->whereKey($website)->firstOrFail();
        $proof = $ownership->instructions($site);
        abort_unless($proof !== null, 404);

        return response($proof['file_content']."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$proof['file_name'].'"', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function challenge(Request $request, string $organization, string $website): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'websites');
        $site = $tenant->websites()->whereKey($website)->firstOrFail();
        app(WebsiteClaims::class)->issue($site, $request->user());

        return back()->with('status', 'Add the iTechOrbit meta tag to your homepage or upload the verification text file to your website root, then check ownership.');
    }

    public function verify(Request $request, string $organization, string $website, WebsiteOwnership $ownership): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'websites');
        $site = $tenant->websites()->whereKey($website)->firstOrFail();
        if (! $ownership->verify($site)) {
            $site->refresh();
            if ($site->claim_proof_expires_at?->isFuture() && in_array(app(WebsiteClaims::class)->status($site), ['claimed_elsewhere', 'conflict'], true)) {
                return back()->with('status', 'Recent website-control proof is available. The existing claim remains protected; your organization owner can request a transfer.');
            }
            throw ValidationException::withMessages(['website' => 'Verification did not grant ownership. Check the current proof and challenge expiry. If this website is already claimed, use the ownership-transfer process after proving control.']);
        }
        Audit::record($request->user(), $tenant, 'website.verified', $site->id);

        return back()->with('status', 'Website ownership verified. Proof is rechecked before every crawl batch.');
    }

    public function crawl(Request $request, string $organization, string $chatbot): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        app(RequestWebsiteSync::class)->queue($tenant, $chatbot, $request->user());

        return back()->with('status', 'Website synchronization queued.');
    }
}
