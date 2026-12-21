<?php

namespace App\Jobs;

use App\Models\AccessInvitation;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class SendAccessInvitation implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 45;

    public function __construct(public string $invitationId, private string $token) {}

    public function handle(): void
    {
        $invite = AccessInvitation::whereKey($this->invitationId)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $invite || ! hash_equals($invite->token_hash, hash('sha256', $this->token))) {
            return;
        }
        Notifications::route('mail', $invite->email)->notify(new AccessInvitationMail(url('/invitations/accept').'#token='.$this->token, $invite->organization->name ?? 'iTechOrbit Cloud'));
    }
}
class AccessInvitationMail extends Notification
{
    public function __construct(private string $url, private string $workspace) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Your iTechOrbit Cloud invitation')->line('You are invited to '.$this->workspace.'.')->action('Accept invitation', $this->url)->line('This invitation expires in 48 hours. Existing account passwords are never changed.');
    }
}
