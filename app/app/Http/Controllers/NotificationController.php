<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverBusinessNotification;
use App\Models\NotificationDelivery;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $admin = $request->route('administration') === 'administration';
        if ($admin) {
            Gate::authorize('platform.notifications.manage');
        }
        $rows = NotificationDelivery::when(! $admin, fn ($q) => $q->where('user_id', $request->user()->id))->with('event', 'user:id,name,email')->latest()->paginate(25)->through(fn ($d) => ['id' => $d->id, 'type' => $d->event->type, 'organization_id' => $d->event->organization_id, 'state' => $d->state, 'read_at' => $d->read_at, 'sent_at' => $d->sent_at, 'failed_at' => $d->failed_at, 'created_at' => $d->created_at, 'attempts' => $d->attempts, 'recipient' => $admin ? $d->user->email : null]);

        return Inertia::render('Notifications', ['deliveries' => $rows, 'administration' => $admin, 'mailCaptureUrl' => app()->environment(['local', 'development']) ? config('mail.capture_url') : null]);
    }

    public function read(Request $request): RedirectResponse
    {
        NotificationDelivery::where('user_id', $request->user()->id)->whereKey($request->route('delivery'))->firstOrFail()->update(['read_at' => now()]);

        return back();
    }

    public function retry(Request $request): RedirectResponse
    {
        Gate::authorize('platform.notifications.manage');
        $delivery = NotificationDelivery::findOrFail($request->route('delivery'));
        abort_unless($delivery->state === 'failed' && ! $delivery->sent_at, 422);
        $delivery->update(['state' => 'pending', 'failed_at' => null, 'failure_code' => null]);
        DeliverBusinessNotification::dispatch($delivery->id);
        Audit::record($request->user(), null, 'notification.retry', $delivery->id);

        return back()->with('status', 'Notification delivery queued again.');
    }
}
