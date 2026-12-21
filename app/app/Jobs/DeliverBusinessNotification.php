<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Models\OutboxEvent;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class DeliverBusinessNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 45;

    public function __construct(public string $deliveryId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        $lock = Cache::lock('business-delivery:'.$this->deliveryId, 90);
        if (! $lock->get()) {
            $this->release(100);

            return;
        }
        try {
            $delivery = NotificationDelivery::find($this->deliveryId);
            if (! $delivery) {
                return;
            }
            if ($delivery->sent_at) {
                return;
            }$user = User::findOrFail($delivery->user_id);
            if (! $user->is_active || ! $user->hasVerifiedEmail()) {
                return;
            }$event = OutboxEvent::find($delivery->outbox_event_id);
            if (! $event) {
                return;
            }
            $delivery->increment('attempts');
            $text = 'There is an update to your iTechOrbit Cloud organization: '.str_replace('.', ' ', $event->type).'. Sign in to review your subscription and account. Trial expiration never deletes your organization. Automatic trial cleanup is not enabled.';
            if (str_starts_with($event->type, 'website.claim.')) {
                $path = $event->organization_id ? '/organizations/'.$event->organization_id.'/website-claims' : '/administration/website-claims';
                $text = 'Website ownership update: '.str_replace('.', ' ', $event->type).'. Sign in to review: '.rtrim((string) config('app.url'), '/').$path.'. Website claim transfers never move subscriptions, payments, knowledge or conversation history.';
            }
            Mail::raw($text, function (Message $message) use ($user, $delivery): void {
                $message->to($user->email)->subject('iTechOrbit Cloud · organization update');
                $message->getSymfonyMessage()->getHeaders()->addTextHeader('X-iTechOrbit-Delivery-ID', $delivery->id);
                $message->getSymfonyMessage()->getHeaders()->addIdHeader('Message-ID', 'itoc-'.$delivery->id.'@cloud.itechorbit.local');
            });
            $delivery->update(['state' => 'sent', 'sent_at' => now(), 'failed_at' => null, 'failure_code' => null]);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $error): void
    {
        NotificationDelivery::whereKey($this->deliveryId)->whereNull('sent_at')->update(['state' => 'failed', 'failed_at' => now(), 'failure_code' => 'transport_failed']);
    }
}
