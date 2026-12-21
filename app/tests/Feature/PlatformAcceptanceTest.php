<?php

namespace Tests\Feature;

use App\Access\Catalog;
use App\Domain\Notifications\Lifecycle;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Http\Middleware\WidgetCors;
use App\Jobs\DeliverBusinessNotification;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Services\Access;
use Database\Seeders\CatalogSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const CLOUD = ['platform.view', 'platform.plan.manage', 'platform.plans.manage', 'platform.subscriptions.manage', 'platform.organizations.manage', 'platform.organization-roles.manage'];

    private const PRIVATE = ['websites.update', 'websites.delete', 'knowledge.view', 'knowledge.create', 'knowledge.update', 'knowledge.upload', 'knowledge.sync', 'conversations.view', 'conversations.export'];

    private const PUBLIC = ['organization.update', 'branding.view', 'branding.update', 'workspace.view', 'members.view', 'members.invite', 'members.assign', 'members.suspend', 'roles.view', 'roles.create', 'roles.update', 'roles.archive', 'websites.view', 'websites.create', 'websites.verify', 'chatbots.use', 'chatbots.view', 'chatbots.create', 'chatbots.update', 'chatbots.publish', 'keys.view', 'keys.create', 'keys.revoke', 'subscriptions.view', 'subscriptions.manage', 'audit.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function actor(string $key): User
    {
        return User::factory()->create(['platform_role_id' => PlatformRole::where('key', $key)->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
    }

    /** @return array{User,Organization} */
    private function team(string $name): array
    {
        $owner = User::factory()->create();
        $org = Organization::create(['name' => $name]);
        $org->users()->attach($owner->id, ['role_id' => $org->roles()->where('key', 'owner')->value('id')]);

        return [$owner, $org];
    }

    public function test_ai_assistant_name_migration_updates_only_default_product_branding(): void
    {
        $this->seed(CatalogSeeder::class);
        $product = Product::where('code', 'ai-chatbot')->firstOrFail();
        $product->update(['name' => 'AI Chatbot']);
        $migration = require database_path('migrations/2026_10_31_000008_rename_ai_assistant.php');
        $migration->up();
        $this->assertSame('iTechOrbit AI Assistant', $product->fresh()->name);
        $product->update(['name' => 'Custom organization product branding']);
        $migration->up();
        $this->assertSame('Custom organization product branding', $product->fresh()->name);
    }

    public function test_application_web_mutations_keep_csrf_and_explicit_authentication_boundaries(): void
    {
        $this->app->make(Kernel::class);
        $router = app('router');
        $web = $router->getMiddlewareGroups()['web'];
        $this->assertTrue(collect($web)->contains(fn ($class) => is_a($class, PreventRequestForgery::class, true)), 'All web mutations must retain Laravel request-forgery protection.');
        $onboarding = ['organizations', 'organizations/{organization}/draft', 'settings/profile', 'settings/password'];
        $invitation = ['invitations/accept', 'invitations/inspect'];
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            if ($route->getDomain() !== config('cloud.dashboard_host') || array_intersect($route->methods(), ['POST', 'PATCH', 'PUT', 'DELETE']) === [] || str_starts_with($route->getActionName(), 'Laravel')) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            if (str_starts_with($route->uri(), 'widget/v1/')) {
                $this->assertContains('api', $middleware);
                $this->assertContains(WidgetCors::class, $middleware);
                $this->assertContains('throttle:widget-public', $middleware);
                $this->assertNotContains('web', $middleware);

                continue;
            }
            $this->assertContains('web', $middleware, $route->uri());
            if ($route->uri() === 'two-factor-challenge/cancel') {
                $this->assertContains('guest', $middleware);
            } elseif (in_array($route->uri(), $invitation, true)) {
                $this->assertContains('throttle:10,1', $middleware);
            } else {
                $this->assertContains('auth', $middleware, $route->uri());
                if (! in_array($route->uri(), $onboarding, true)) {
                    $this->assertContains('verified', $middleware, $route->uri());
                    $this->assertContains('privileged.mfa', $middleware, $route->uri());
                }
            }
            $checked++;
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function test_independent_permission_matrix_covers_every_published_action_for_three_roles_and_two_tenants(): void
    {
        $super = $this->actor('super_admin');
        $cloud = $this->actor('cloud_admin');
        [$owner, $org] = $this->team('Owned organization');
        [$other, $foreign] = $this->team('Foreign organization');
        foreach ([$org, $foreign] as $tenant) {
            $site = $tenant->websites()->create(['name' => 'Verified matrix site', 'origin' => 'https://matrix-'.$tenant->id.'.example.com']);
            $this->establishWebsiteClaim($site);
            app(Purchases::class)->complimentary($super, $tenant, Plan::where('code', 'standard')->firstOrFail(), 'Synthetic acceptance grant, no payment');
        }
        $access = app(Access::class);
        $this->assertEqualsCanonicalizing([...self::PUBLIC, ...self::PRIVATE], array_keys(Catalog::organization()), 'Every new organization action needs an explicit expected matrix entry.');
        foreach (['super' => $super, 'cloud' => $cloud, 'owner' => $owner] as $role => $user) {
            foreach (array_keys(Catalog::platform()) as $code) {
                $this->assertSame($role === 'super' || ($role === 'cloud' && in_array($code, self::CLOUD, true)), $access->platform($user, $code), $role.' '.$code);
            }
            foreach (['own' => $org, 'foreign' => $foreign] as $scope => $tenant) {
                foreach ([...self::PUBLIC, ...self::PRIVATE] as $code) {
                    $expected = $role === 'owner' ? $scope === 'own' : in_array($code, self::PUBLIC, true);
                    $this->assertSame($expected, $access->organization($user, $tenant, $code), $role.' '.$scope.' '.$code);
                }
            }
        }
        $org->allowedPermissions()->detach(Permission::where('code', 'members.invite')->value('id'));
        foreach ([$super, $cloud, $owner] as $user) {
            $this->assertFalse($access->organization($user, $org, 'members.invite'));
        }
        $org->forceFill(['is_active' => false])->save();
        foreach ([$super, $cloud, $owner] as $user) {
            foreach ([...self::PUBLIC, ...self::PRIVATE] as $code) {
                $this->assertFalse($access->organization($user, $org, $code));
            }
        }
    }

    public function test_server_read_action_matrix_covers_platform_and_organization_lists(): void
    {
        $super = $this->actor('super_admin');
        $cloud = $this->actor('cloud_admin');
        [$owner, $org] = $this->team('Read action organization');
        [$other, $foreign] = $this->team('Foreign read organization');
        $this->actingAs($owner)->getJson('http://cloud.localhost/organizations/'.$org->id.'/manage/conversations')->assertForbidden();
        foreach ([$org, $foreign] as $tenant) {
            app(Purchases::class)->complimentary($super, $tenant, Plan::where('code', 'standard')->firstOrFail(), 'Synthetic entitled read acceptance fixture');
        }
        $cloudAllowed = ['organizations', 'registration', 'plans', 'subscriptions'];
        $platform = ['organizations', 'users', 'roles', 'invitations', 'audit', 'registration', 'plans', 'purchases', 'approvals', 'grants', 'subscriptions', 'trials', 'overrides', 'promotions', 'usage', 'notifications'];
        foreach (['super' => $super, 'cloud' => $cloud, 'owner' => $owner] as $role => $user) {
            $this->actingAs($user);
            foreach ($platform as $resource) {
                $response = $this->getJson('http://cloud.localhost/administration/manage/'.$resource);
                $this->assertSame($role === 'super' || ($role === 'cloud' && in_array($resource, $cloudAllowed, true)) ? 200 : 403, $response->status(), $role.' platform '.$resource);
            }
            foreach (['users', 'roles', 'invitations', 'audit', 'purchases', 'subscriptions', 'usage', 'websites', 'chatbots', 'knowledge', 'conversations', 'keys'] as $resource) {
                $status = $role !== 'owner' && in_array($resource, ['knowledge', 'conversations'], true) ? 403 : 200;
                $response = $this->getJson('http://cloud.localhost/organizations/'.$org->id.'/manage/'.$resource);
                $this->assertSame($status, $response->status(), $role.' organization '.$resource);
                if ($role === 'owner') {
                    $this->getJson('http://cloud.localhost/organizations/'.$foreign->id.'/manage/'.$resource)->assertNotFound();
                }
            }
        }
    }

    public function test_legacy_and_current_plan_grants_authorize_the_same_operations_without_other_privileges(): void
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        foreach (['platform.plan.manage', 'platform.plans.manage'] as $index => $code) {
            $role = PlatformRole::create(['key' => 'price'.$index, 'name' => 'Pricing acceptance', 'rank' => 20]);
            $role->permissions()->sync(Permission::where('code', $code)->pluck('id'));
            $role->delegablePermissions()->sync(Permission::where('code', $code)->pluck('id'));
            $user = User::factory()->create(['platform_role_id' => $role->id, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
            foreach (['platform.plan.manage', 'platform.plans.manage'] as $spelling) {
                $this->assertTrue(app(Access::class)->platform($user, $spelling));
                $this->assertContains($spelling, app(Access::class)->platformBudget($user));
            }
            $this->assertFalse(app(Access::class)->platform($user, 'platform.payments.verify'));
            $this->assertFalse(app(Access::class)->platform($user, 'platform.roles.assign'));
            $this->actingAs($user)->getJson('http://cloud.localhost/administration/manage/plans/'.$plan->id.'/edit')->assertOk();
            $this->patch('http://cloud.localhost/administration/commerce/plans/'.$plan->id, ['monthly_responses' => 1200, 'indexed_pages' => 60, 'price_minor' => 1200, 'currency' => 'USD', 'is_active' => true, 'is_public' => true, 'is_purchasable' => true])->assertSessionHasNoErrors();
            $this->patch('http://cloud.localhost/administration/plan', ['price_minor' => 1300, 'currency' => 'USD', 'limits' => array_diff_key(ProductCatalog::defaults(), ['branding' => true, 'staff_roles' => true])])->assertSessionHasNoErrors();
        }
    }

    public function test_all_plan_write_endpoints_require_recent_password_and_owner_cannot_write(): void
    {
        $cloud = $this->actor('cloud_admin');
        $owner = User::factory()->create();
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $before = $plan->versions()->count();
        foreach (['/administration/plan', '/administration/commerce/plans/'.$plan->id] as $path) {
            $this->actingAs($cloud)->withSession(['auth.password_confirmed_at' => 0])->patchJson('http://cloud.localhost'.$path, [])->assertStatus(423);
            $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->patchJson('http://cloud.localhost'.$path, [])->assertForbidden();
        }
        $this->assertSame($before, $plan->versions()->count());
    }

    public function test_cloud_admin_cannot_approve_evidence_grant_access_or_escalate_and_denied_writes_have_no_effect(): void
    {
        $cloud = $this->actor('cloud_admin');
        [$owner, $org] = $this->team('Payment acceptance');
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        $purchase = app(Purchases::class)->request($org, $owner, $plan, 'acceptance-denied-001');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'bank', 'Synthetic unverified evidence');
        $this->actingAs($cloud)->postJson('http://cloud.localhost/administration/commerce/purchases/'.$purchase->id.'/review', ['decision' => 'approved', 'reason' => 'Attempted unauthorized approval', 'method' => 'bank', 'transaction_id' => 'not-trusted', 'amount_minor' => 1234, 'currency' => 'USD'])->assertForbidden();
        $this->postJson('http://cloud.localhost/administration/commerce/complimentary', [])->assertForbidden();
        $this->patchJson('http://cloud.localhost/administration/access/accounts/'.$owner->id, ['role_id' => PlatformRole::where('key', 'super_admin')->value('id')])->assertForbidden();
        $this->patchJson('http://cloud.localhost/administration/access/menus/overview', ['enabled' => false])->assertForbidden();
        $this->assertSame('pending_verification', $purchase->fresh()->state);
        $this->assertNull($owner->fresh()->platform_role_id);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_payment_review_notices_include_super_admin_and_authorized_reviewers_only_and_are_retry_safe(): void
    {
        Bus::fake([DeliverBusinessNotification::class]);
        $super = $this->actor('super_admin');
        $cloud = $this->actor('cloud_admin');
        $disabled = $this->actor('super_admin');
        $disabled->forceFill(['is_active' => false])->save();
        $unverified = $this->actor('super_admin');
        $unverified->forceFill(['email_verified_at' => null])->save();
        $role = PlatformRole::create(['key' => 'pay_review', 'name' => 'Payment reviewer', 'rank' => 20]);
        $role->permissions()->sync(Permission::where('code', 'platform.payments.verify')->pluck('id'));
        $reviewer = User::factory()->create(['platform_role_id' => $role->id]);
        $archivedRole = PlatformRole::create(['key' => 'old_review', 'name' => 'Archived reviewer', 'rank' => 20]);
        $archivedRole->forceFill(['archived_at' => now()])->save();
        $archivedRole->permissions()->sync(Permission::where('code', 'platform.payments.verify')->pluck('id'));
        $archived = User::factory()->create(['platform_role_id' => $archivedRole->id]);
        [$owner, $org] = $this->team('Reviewer notifications');
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        $purchase = app(Purchases::class)->request($org, $owner, $plan, 'review-notice-acceptance');
        app(Purchases::class)->submit($org, $owner, $purchase->id, 'bank', 'Synthetic notification evidence');
        $event = OutboxEvent::where('type', 'payment.submitted')->where('subject_id', $purchase->id)->firstOrFail();
        $this->assertEqualsCanonicalizing([$super->id, $reviewer->id], $event->recipients()->pluck('users.id')->all());
        foreach ([$cloud, $disabled, $unverified, $archived] as $excluded) {
            $this->assertFalse($event->recipients()->whereKey($excluded->id)->exists());
        }
        app(Lifecycle::class)->tick();
        app(Lifecycle::class)->tick();
        $deliveries = NotificationDelivery::where('outbox_event_id', $event->id)->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$owner->id, $super->id, $reviewer->id], $deliveries);
    }

    public function test_owner_evidence_editor_returns_to_validated_list_when_purchase_becomes_read_only(): void
    {
        $plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($plan, ProductCatalog::defaults(), 1234, 'USD');
        $plan->update(['is_purchasable' => true]);
        foreach (['filtered', 'external', 'foreign', 'backslash'] as $kind) {
            [$owner, $org] = $this->team('Evidence return '.$kind);
            $purchase = app(Purchases::class)->request($org, $owner, $plan, 'evidence-return-'.$kind);
            $base = '/organizations/'.$org->id.'/manage/purchases';
            $filtered = $base.'?state=pending_verification';
            $back = match ($kind) {
                'filtered' => $filtered, 'external' => '//evil.example/return', 'foreign' => '/organizations/00000000000000000000000000/manage/purchases', default => '/\\evil.example/return'
            };
            $this->actingAs($owner)->from('http://cloud.localhost'.$base.'/'.$purchase->id.'/edit')
                ->post('http://cloud.localhost/organizations/'.$org->id.'/billing/purchases/'.$purchase->id.'/payment?return_to='.rawurlencode($back), ['method' => 'bank', 'reference' => 'Synthetic return-path evidence'])->assertRedirect($kind === 'filtered' ? $filtered : $base);
            $this->assertSame('pending_verification', $purchase->fresh()->state);
            $this->get('http://cloud.localhost'.$base)->assertOk();
            $this->getJson('http://cloud.localhost'.$base.'/'.$purchase->id.'/edit')->assertForbidden();
        }
    }

    public function test_owner_to_super_admin_purchase_cycle_is_isolated_idempotent_and_audited(): void
    {
        $super = $this->actor('super_admin');
        $cloud = $this->actor('cloud_admin');
        [$owner, $org] = $this->team('Full-cycle organization');
        [$other, $foreign] = $this->team('Second independent organization');
        $site = $org->websites()->create(['name' => 'Purchased website', 'origin' => 'https://purchase.example.com']);
        $plan = Plan::where('code', 'standard')->firstOrFail();
        $this->actingAs($cloud)->patch('http://cloud.localhost/administration/commerce/plans/'.$plan->id, ['monthly_responses' => 1000, 'indexed_pages' => 50, 'price_minor' => 1234, 'currency' => 'USD', 'is_active' => true, 'is_public' => true, 'is_purchasable' => true])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post('http://cloud.localhost/organizations/'.$org->id.'/billing/purchases', ['website_id' => $site->id, 'plan_id' => $plan->id, 'idempotency_key' => 'acceptance-full-cycle-001'])->assertSessionHasNoErrors();
        $purchase = PurchaseRequest::where('organization_id', $org->id)->firstOrFail();
        $this->actingAs($other)->postJson('http://cloud.localhost/organizations/'.$foreign->id.'/billing/purchases/'.$purchase->id.'/payment', ['method' => 'bank', 'reference' => 'Forged foreign evidence'])->assertNotFound();
        $this->actingAs($owner)->post('http://cloud.localhost/organizations/'.$org->id.'/billing/purchases/'.$purchase->id.'/payment', ['method' => 'bank', 'reference' => 'Synthetic cycle evidence'])->assertSessionHasNoErrors();
        $this->assertSame('pending_verification', $purchase->fresh()->state);
        $this->assertDatabaseCount('subscriptions', 0);
        app(Purchases::class)->review($super, $purchase->id, 'information_required', 'Synthetic additional evidence required');
        $this->actingAs($owner)->post('http://cloud.localhost/organizations/'.$org->id.'/billing/purchases/'.$purchase->id.'/payment', ['method' => 'bank', 'reference' => 'Synthetic additional evidence'])->assertSessionHasNoErrors();
        app(Purchases::class)->review($super, $purchase->id, 'approved', 'Synthetic trusted payment fixture', 'bank', 'ACCEPTANCE-TRANSACTION-001', 1234, 'USD');
        app(Purchases::class)->review($super, $purchase->id, 'approved', 'Synthetic trusted payment fixture', 'bank', 'ACCEPTANCE-TRANSACTION-001', 1234, 'USD');
        $this->assertSame('approved', $purchase->fresh()->state);
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('organization_products', 1);
        $this->assertFalse(app(Access::class)->organization($owner, $org, 'keys.create'));
        $this->establishWebsiteClaim($site);
        $this->assertTrue(app(Access::class)->organization($owner, $org, 'keys.create'));
        $this->assertFalse(app(Access::class)->organization($owner, $foreign, 'keys.create'));
        $this->assertTrue(DB::table('audit_events')->where('organization_id', $org->id)->exists());
    }
}
