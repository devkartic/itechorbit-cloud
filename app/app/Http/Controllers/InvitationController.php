<?php

namespace App\Http\Controllers;

use App\Services\AccessInvitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('auth/AcceptInvitation');
    }

    public function inspect(Request $request, AccessInvitations $invitations): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $invite = $invitations->usable($data['token']);

        return response()->json(['email' => $invite->email, 'workspace' => $invite->organization->name ?? 'iTechOrbit Cloud', 'role' => $invite->organizationRole->name ?? $invite->platformRole->name ?? 'Customer', 'expires_at' => $invite->expires_at])->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, AccessInvitations $invitations): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64', 'name' => 'sometimes|string|max:100', 'password' => 'sometimes|string', 'password_confirmation' => 'sometimes|string']);
        $user = $invitations->accept($data['token'], $request->user(), $data);
        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['redirect' => route('dashboard')])->header('Cache-Control', 'no-store');
    }
}
