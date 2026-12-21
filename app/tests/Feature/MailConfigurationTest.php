<?php

namespace Tests\Feature;

use App\Domain\Notifications\Events;
use App\Jobs\DeliverBusinessNotification;
use App\Jobs\SendAccessInvitation;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\User;
use App\Services\AccessInvitations;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MailConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_email_flow_uses_the_configured_default_mailer_and_sender(): void
    {
        $this->seed(CatalogSeeder::class);
        config(['mail.default' => 'configured', 'mail.mailers.configured' => ['transport' => 'array'], 'mail.from.address' => 'configured@example.test', 'mail.from.name' => 'Configured sender']);
        $user = User::factory()->unverified()->create();
        $user->sendEmailVerificationNotification();
        $user->sendPasswordResetNotification('synthetic-reset-token');

        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Mail configuration fixture']);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);
        Bus::fake([SendAccessInvitation::class]);
        $result = app(AccessInvitations::class)->create($owner, $org, 'invite@example.test', $org->roles()->where('key', 'member')->firstOrFail());
        (new SendAccessInvitation($result['invitation']->id, explode('#token=', $result['url'])[1]))->handle();

        $event = Events::record('subscription.activated', 'configured-mail-fixture', $org->id);
        $delivery = NotificationDelivery::create(['outbox_event_id' => $event->id, 'user_id' => $owner->id, 'state' => 'pending']);
        (new DeliverBusinessNotification($delivery->id))->handle();
        $messages = Mail::mailer('configured')->getSymfonyTransport()->messages();
        $this->assertCount(4, $messages);
        foreach ($messages as $message) {
            $sender = $message->getOriginalMessage()->getFrom()[0];
            $this->assertSame('configured@example.test', $sender->getAddress());
            $this->assertSame('Configured sender', $sender->getName());
        }
        $this->assertNotNull($delivery->fresh()->sent_at);
    }

    public function test_inbox_link_is_explicit_and_limited_to_local_environments(): void
    {
        $this->withoutVite();
        $this->app->instance('env', 'development');
        $this->actingAs(User::factory()->create());
        config(['mail.capture_url' => null, 'mail.mailers.smtp.host' => 'sandbox.smtp.mailtrap.io']);
        $url = 'http://cloud.localhost/notifications';
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('mailCaptureUrl', null));
        config(['mail.capture_url' => 'http://127.0.0.1:18083']);
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('mailCaptureUrl', 'http://127.0.0.1:18083'));
        $this->app->instance('env', 'production');
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('mailCaptureUrl', null));
    }
}
