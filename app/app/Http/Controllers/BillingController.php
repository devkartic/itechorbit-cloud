<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Billing;
use App\Models\Chatbot;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Organization;
use App\Models\Plan;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    public function preview(Request $request, Billing $billing): JsonResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $data = $request->validate(['subscription_id' => 'required|ulid', 'plan_id' => 'required|ulid', 'billing_interval' => 'required|in:monthly,yearly']);
        $quote = DB::transaction(function () use ($org, $data, $billing, $request): array {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $s = $org->subscriptions()->whereKey($data['subscription_id'])->firstOrFail();
            $plan = Plan::where('product_id', $s->product_id)->where('is_active', true)->where('is_public', true)->where('is_purchasable', true)->findOrFail($data['plan_id']);

            return $billing->preview($s->ownership, $plan->latestVersion, $data['billing_interval'], $request->user());
        });

        return response()->json($quote)->header('Cache-Control', 'no-store');
    }

    public function schedule(Request $request, Billing $billing): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $data = $request->validate(['subscription_id' => 'required|ulid', 'plan_id' => 'required|ulid', 'billing_interval' => 'required|in:monthly,yearly']);
        $s = $org->subscriptions()->findOrFail($data['subscription_id']);
        $plan = Plan::where('product_id', $s->product_id)->findOrFail($data['plan_id']);
        $billing->schedule($org, $request->user(), $s, $plan->latestVersion, $data['billing_interval']);

        return back()->with('status', 'Plan change scheduled. Current prepaid entitlements remain until renewal; the new period requires verified payment.');
    }

    public function settings(Request $request, Billing $billing): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'subscriptions');
        $data = $request->validate(['subscription_id' => 'required|ulid', 'action' => 'required|in:cancel,resume,cancel_change']);
        $billing->settings($org, $request->user(), $data['subscription_id'], $data['action']);

        return back()->with('status', 'Subscription preference saved. Paid coverage and usage history are preserved.');
    }

    public function approveChatbot(Request $request): RedirectResponse
    {
        Gate::authorize('platform.subscriptions.manage');
        $data = $request->validate(['reason' => 'required|string|min:10|max:500']);
        DB::transaction(function () use ($request, $data): void {
            $candidate = Chatbot::findOrFail($request->route('chatbot'));
            $org = Organization::whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
            $bot = $org->chatbots()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if (! $bot->admin_approved_at) {
                $bot->forceFill(['admin_approved_at' => now(), 'admin_approved_by' => $request->user()->id])->save();
                Audit::record($request->user(), $org, 'chatbot.approved', $bot->id, ['reason' => $data['reason']]);
            }
        }, 3);

        return back()->with('status', 'AI Assistant approved. Subscription payment, website ownership and publication requirements still apply.');
    }

    public function invoice(Request $request): JsonResponse|Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        Gate::authorize('subscriptions.view', $org);
        $invoice = Invoice::where('organization_id', $org->id)->findOrFail($request->route('invoice'));

        $data = ['organization' => $org->only('id', 'name'), 'invoice' => $invoice, 'items' => InvoiceItem::where('invoice_id', $invoice->id)->get()];

        return $request->expectsJson() ? response()->json($data)->header('Cache-Control', 'no-store') : Inertia::render('Invoice', $data);
    }
}
