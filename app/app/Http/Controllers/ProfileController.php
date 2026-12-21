<?php

namespace App\Http\Controllers;

use App\Domain\Notifications\Events;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/Profile');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 401);
        $verified = $user->hasVerifiedEmail();
        abort_if(! $verified && $request->has('name') && $request->input('name') !== $user->name, 403, 'Verify your email before editing your profile name.');
        $data = $request->validate([
            'name' => [$verified ? 'required' : 'sometimes', 'string', 'max:100'],
            'email' => ['required', 'email', 'lowercase', 'max:255', Rule::unique('users')->ignore($user->id)],
        ]);
        $user->fill($data);
        $emailChanged = $user->isDirty('email');
        if ($emailChanged) {
            $user->email_verified_at = null;
        }
        $user->save();
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return back()->with('status', $emailChanged ? 'Email updated. Verify your new address to unlock your workspace.' : 'Profile updated.');
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);
        $user = $request->user();
        abort_unless($user !== null, 401);
        $user->update(['password' => $data['password'], 'remember_token' => null, 'auth_version' => $user->auth_version + 1]);
        $request->session()->put('auth.version', $user->auth_version);
        $request->session()->regenerate();
        Events::record('security.password.changed', 'security:'.Str::ulid(), null, (string) $user->id, [$user->id]);

        return back()->with('status', 'Password updated.');
    }
}
