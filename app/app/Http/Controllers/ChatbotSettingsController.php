<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\Access;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ChatbotSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        abort_unless(app(Access::class)->organization($request->user(), $org, 'chatbots.view'), 403);
        $bot = $org->chatbots()->findOrFail($request->route('chatbot'));

        return Inertia::render('ChatbotSettings', ['organization' => $org->only('id', 'name'), 'chatbot' => [...$bot->only('id', 'welcome_message', 'brand_color', 'status'), 'name' => $bot->displayName()], 'canUpdate' => app(Access::class)->organization($request->user(), $org, 'chatbots.update')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $data = $request->validate(['welcome_message' => 'required|string|max:500', 'brand_color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D']);
        DB::transaction(function () use ($org, $request, $data): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            abort_unless(app(Access::class)->organization($request->user(), $org, 'chatbots.update'), 403);
            $bot = $org->chatbots()->findOrFail($request->route('chatbot'));
            $bot->update([...$data, 'name' => mb_substr($bot->website->name, 0, 87).' AI Assistant']);
            Audit::record($request->user(), $org, 'chatbot.settings.updated', $bot->id);
        }, 3);

        return back()->with('status', 'AI Assistant settings saved.');
    }
}
