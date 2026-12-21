<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\Ownership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OwnershipController extends Controller
{
    public function index(Request $request, Ownership $ownership): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $owner = $ownership->owner($org, $request->user());
        $pending = $org->ownershipTransfers()->where('recipient_id', $request->user()->id)->where('state', 'pending')->where('expires_at', '>', now())->exists();
        abort_unless($owner || $pending, 403);

        return Inertia::render('Ownership', ['organization' => $org->only('id', 'name'), 'isOwner' => $owner, 'userId' => $request->user()->id,
            'members' => $owner ? $org->users()->wherePivot('is_active', true)->where('users.is_active', true)->whereNotNull('email_verified_at')->get(['users.id', 'name', 'email']) : [],
            'transfers' => $org->ownershipTransfers()->when(! $owner, fn ($q) => $q->where('recipient_id', $request->user()->id))->with('initiator:id,name', 'recipient:id,name')->latest()->limit(30)->get()->map(fn ($t) => ['id' => $t->id, 'state' => $t->state, 'expires_at' => $t->expires_at, 'recipient_id' => $t->recipient_id, 'recipient' => $t->recipient->name, 'initiator' => $t->initiator->name])]);
    }

    public function store(Request $request, Ownership $ownership): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $data = $request->validate(['recipient_id' => 'required|integer']);
        $recipient = $org->users()->findOrFail($data['recipient_id']);
        $ownership->initiate($org, $request->user(), $recipient);

        return back()->with('status', 'Ownership transfer requested. The recipient must accept within 24 hours.');
    }

    public function decide(Request $request, Ownership $ownership): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $data = $request->validate(['accept' => 'required|boolean']);
        $ownership->decide($org, $request->user(), (string) $request->route('transfer'), $data['accept']);

        return back()->with('status', 'Ownership transfer updated.');
    }
}
