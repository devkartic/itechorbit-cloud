<?php

namespace Tests\Feature;

use App\AI\Ingestion\AuthorizedKnowledge;
use App\AI\Ingestion\IndexIdentity;
use App\AI\Ingestion\ManualKnowledge;
use App\AI\ProviderFailure;
use App\AI\Rag\CompletionError;
use App\AI\Rag\WidgetAccess;
use App\AI\VectorScope;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Purchases\Purchases;
use App\Models\Chatbot;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\Website;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class WebsiteProductPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private User $admin;

    private Plan $plan;

    private Website $first;

    private Website $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(CatalogSeeder::class);
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create(['platform_role_id' => PlatformRole::where('key', 'super_admin')->value('id'), 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->org = Organization::create(['name' => 'Two website customer']);
        $this->org->users()->attach($this->owner->id, ['role_id' => $this->org->roles()->where('key', 'owner')->value('id')]);
        $this->first = $this->org->websites()->create(['name' => 'Website A', 'origin' => 'https://first.example.com']);
        $this->second = $this->org->websites()->create(['name' => 'Website B', 'origin' => 'https://second.example.com']);
        $this->plan = Plan::where('code', 'standard')->firstOrFail();
        app(ProductCatalog::class)->publish($this->plan, ProductCatalog::defaults(1, 10), 1000, 'USD');
        $this->plan->update(['is_active' => true, 'is_public' => true, 'is_purchasable' => true]);
    }

    private function purchase(Website $site): PurchaseRequest
    {
        return app(Purchases::class)->request($this->org, $this->owner, $this->plan, 'purchase-'.$site->id, null, $site->id);
    }

    private function approve(PurchaseRequest $purchase): void
    {
        app(Purchases::class)->submit($this->org, $this->owner, $purchase->id, 'bank', 'reference-'.$purchase->id);
        app(Purchases::class)->review($this->admin, $purchase->id, 'approved', 'Verified individual website payment', 'bank', 'transaction-'.$purchase->id, 1000, 'USD');
    }

    private function bot(Website $site): Chatbot
    {
        $this->establishWebsiteClaim($site);

        return $this->org->chatbots()->create(['website_id' => $site->id, 'name' => $site->name.' Assistant', 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome', 'status' => 'published']);
    }

    public function test_each_website_needs_its_own_purchase_and_approval(): void
    {
        $first = $this->purchase($this->first);
        $second = $this->purchase($this->second);
        $this->assertNotSame($first->organization_product_id, $second->organization_product_id);
        $this->assertSame($this->first->id, $first->ownership->website_id);
        $this->assertSame($this->second->id, $second->ownership->website_id);
        $this->approve($first);
        $this->assertSame('active', app(Subscriptions::class)->active($this->org, $this->first->id)->status);
        try {
            app(Subscriptions::class)->active($this->org, $this->second->id);
            $this->fail('An unpaid website borrowed another website subscription.');
        } catch (ValidationException) {
            $this->assertSame(1, $this->org->subscriptions()->where('status', 'active')->count());
            $this->assertFalse($this->org->subscriptions()->whereHas('ownership', fn ($q) => $q->where('website_id', $this->second->id))->where('status', 'active')->exists());
        }
        $this->approve($second);
        $this->assertSame(2, $this->org->subscriptions()->where('status', 'active')->count());
        $this->assertDatabaseCount('payment_transactions', 2);
        $this->assertNotSame(app(Subscriptions::class)->active($this->org, $this->first->id)->id, app(Subscriptions::class)->active($this->org, $this->second->id)->id);
        $this->expectException(ValidationException::class);
        app(Subscriptions::class)->active($this->org);
    }

    public function test_response_allowances_are_independent_even_with_the_same_request_key(): void
    {
        $this->approve($this->purchase($this->first));
        $this->approve($this->purchase($this->second));
        $ledger = app(UsageLedger::class);
        $a = $ledger->reserve($this->org, 'same-request-key', 'first-answer', $this->first->id);
        $ledger->settle($this->org, $a->id, true);
        $b = $ledger->reserve($this->org, 'same-request-key', 'second-answer', $this->second->id);
        $ledger->settle($this->org, $b->id, true);
        $this->assertNotSame($a->usage_period_id, $b->usage_period_id);
        $this->assertSame([1, 1], $this->org->usagePeriods()->orderBy('id')->pluck('used')->all());
        $this->expectException(ValidationException::class);
        $ledger->reserve($this->org, 'first-over-quota', 'extra-answer', $this->first->id);
    }

    public function test_api_keys_cannot_cross_websites_within_the_same_organization(): void
    {
        $this->approve($this->purchase($this->first));
        $this->approve($this->purchase($this->second));
        $this->establishWebsiteClaim($this->first);
        $bot = $this->bot($this->second);
        $token = 'itoc_'.bin2hex(random_bytes(32));
        $this->org->apiKeys()->create(['website_id' => $this->first->id, 'name' => 'Website A only', 'token_hash' => hash('sha256', $token), 'scopes' => ['usage:read', 'chat:write'], 'expires_at' => now()->addDay()]);
        $this->withToken($token)->getJson('http://api.localhost/v1/usage')->assertOk()->assertJsonPath('responses.limit', 1);
        $this->postJson('http://api.localhost/v1/chat/completions', ['chatbot_id' => $bot->id, 'messages' => [['role' => 'user', 'content' => 'Website B question']]])->assertForbidden()->assertJsonPath('error.code', 'website_key_mismatch');
    }

    public function test_widget_cannot_borrow_a_paid_websites_subscription(): void
    {
        $this->approve($this->purchase($this->first));
        $bot = $this->bot($this->second);
        $this->expectException(CompletionError::class);
        app(WidgetAccess::class)->assertPublished($this->org, $bot->id, $this->second->origin);
    }

    public function test_product_workspace_scopes_modules_and_excludes_the_other_websites_records(): void
    {
        $first = $this->bot($this->first);
        $this->bot($this->second);
        $url = 'http://cloud.localhost/organizations/'.$this->org->id;
        $this->actingAs($this->owner)->get($url.'/products/ai-assistant?product_website='.$this->first->id)->assertInertia(fn (Page $page) => $page->component('ProductWorkspace')->where('product.current.id', $this->first->id)->where('assistant.id', $first->id)->where('subscription', null)->where('navigation', function ($items): bool {
            $items = collect($items);

            return $items->firstWhere('key', 'organization-chatbots')['section'] === 'AI Assistant'
                && $items->firstWhere('key', 'organization-users')['section'] === 'Team'
                && $items->whereIn('section', ['Websites & AI Assistants', 'Knowledge & Conversations'])->isEmpty();
        }));
        $this->get($url.'/manage/chatbots?product_website='.$this->first->id)->assertInertia(fn (Page $page) => $page->has('rows.data', 1)->where('rows.data.0.name', $first->displayName()));
        $this->get($url.'/products/ai-assistant')->assertInertia(fn (Page $page) => $page->where('product.current', null)->has('product.websites', 2));
    }

    public function test_foreign_websites_cannot_receive_an_organizations_purchase(): void
    {
        $other = Organization::create(['name' => 'Foreign organization']);
        $site = $other->websites()->create(['name' => 'Private site', 'origin' => 'https://foreign.example.com']);
        $url = 'http://cloud.localhost/organizations/'.$this->org->id;
        $this->actingAs($this->owner)->post($url.'/billing/purchases', ['website_id' => $site->id, 'plan_id' => $this->plan->id, 'idempotency_key' => 'foreign-purchase-key'])->assertNotFound();
        $this->assertDatabaseCount('purchase_requests', 0);
    }

    public function test_unpaid_website_cannot_create_an_assistant_using_another_sites_purchase(): void
    {
        $this->approve($this->purchase($this->first));
        $url = 'http://cloud.localhost/organizations/'.$this->org->id.'/chatbots';
        $this->actingAs($this->owner)->post($url, ['website_id' => $this->second->id, 'name' => 'Website B assistant', 'welcome_message' => 'Hello', 'brand_color' => '#9270d3'])->assertForbidden();
        $this->assertDatabaseCount('pro_ac_chatbots', 0);
        $this->post($url, ['website_id' => $this->first->id, 'name' => 'Website A assistant', 'welcome_message' => 'Hello', 'brand_color' => '#9270d3'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pro_ac_chatbots', 1);
    }

    public function test_suspending_one_website_preserves_the_other_subscription_and_quota(): void
    {
        $this->approve($this->purchase($this->first));
        $this->approve($this->purchase($this->second));
        $first = app(Subscriptions::class)->active($this->org, $this->first->id);
        $second = app(Subscriptions::class)->active($this->org, $this->second->id);
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($this->admin)->post('http://cloud.localhost/administration/commerce/organizations/'.$this->org->id.'/status', ['subscription_id' => $first->id, 'active' => false, 'reason' => 'Suspend only the selected website'])->assertSessionHasNoErrors();
        $this->assertSame('suspended', $first->fresh()->status);
        $this->assertSame($second->id, app(Subscriptions::class)->active($this->org, $this->second->id)->id);
        $this->assertSame(0, $this->org->usagePeriods()->where('subscription_id', $second->id)->sole()->used);
    }

    public function test_indexed_content_limits_are_separate_for_each_website(): void
    {
        $this->approve($this->purchase($this->first));
        $this->approve($this->purchase($this->second));
        $first = $this->bot($this->first);
        $second = $this->bot($this->second);
        for ($i = 0; $i < 10; $i++) {
            KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $first->id, 'title' => 'First site '.$i, 'kind' => 'text', 'body' => 'Website A reference text.', 'content_hash' => hash('sha256', 'first-'.$i)]);
        }
        $source = app(ManualKnowledge::class)->save($this->org, $this->owner, $second->id, ['kind' => 'text', 'title' => 'Website B reference', 'body' => 'Website B has its own content allowance.']);
        $this->assertSame($second->id, $source->chatbot_id);
        $this->assertDatabaseCount('pro_ac_knowledge_sources', 11);
        $this->expectException(ValidationException::class);
        app(ManualKnowledge::class)->save($this->org, $this->owner, $first->id, ['kind' => 'text', 'title' => 'Over limit', 'body' => 'Website A remains at its limit.']);
    }

    public function test_forged_vector_metadata_cannot_read_another_websites_chunks_in_the_same_organization(): void
    {
        $this->approve($this->purchase($this->first));
        $this->approve($this->purchase($this->second));
        $first = $this->bot($this->first);
        $second = $this->bot($this->second);
        config(['ai.enabled' => true, 'ai.embedding_model' => 'fixture-embed:v1', 'ai.embedding_dimensions' => 3, 'ai.collection' => 'website_fixture', 'ai.qdrant_key' => 'fixture-only']);
        $identity = IndexIdentity::configured();
        $chunks = $revisions = [];
        foreach ([[$first, $this->first], [$second, $this->second]] as [$bot, $site]) {
            $text = 'Private reference for '.$site->name;
            $hash = hash('sha256', $text);
            $source = KnowledgeSource::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'kind' => 'website', 'title' => $site->name, 'body' => $text, 'canonical_url' => $site->origin.'/help', 'url_hash' => hash('sha256', $site->origin.'/help'), 'content_hash' => $hash]);
            $revision = KnowledgeRevision::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'source_id' => $source->id, 'title' => $site->name, 'content_hash' => $hash, 'fingerprint' => $identity->fingerprint($hash), 'embedding_model' => $identity->model, 'dimensions' => $identity->dimensions, 'collection' => $identity->collection, 'status' => 'ready']);
            $source->update(['active_revision_id' => $revision->id]);
            $revisions[] = $revision;
            $chunks[] = KnowledgeChunk::create(['organization_id' => $this->org->id, 'chatbot_id' => $bot->id, 'revision_id' => $revision->id, 'position' => 0, 'text' => $text, 'content_hash' => $hash]);
        }
        $scope = new VectorScope($this->org->id, $second->id, $revisions[1]->id);
        $valid = app(AuthorizedKnowledge::class)->resolve($this->org, $scope, [['id' => $scope->pointId($chunks[1]->id), 'chunk_id' => $chunks[1]->id]]);
        $this->assertSame('Private reference for Website B', $valid[0]['text']);
        $this->expectException(ProviderFailure::class);
        app(AuthorizedKnowledge::class)->resolve($this->org, $scope, [['id' => $scope->pointId($chunks[0]->id), 'chunk_id' => $chunks[0]->id]]);
    }

    public function test_key_creation_editor_and_post_keep_the_selected_website(): void
    {
        $this->approve($this->purchase($this->first));
        $this->establishWebsiteClaim($this->first);
        $url = 'http://cloud.localhost/organizations/'.$this->org->id;
        $this->actingAs($this->owner)->get($url.'/manage/keys/create?product_website='.$this->first->id)->assertInertia(fn (Page $page) => $page->where('values.website_id', $this->first->id));
        $this->postJson($url.'/api-keys', ['website_id' => $this->first->id, 'name' => 'Selected website key', 'scopes' => ['usage:read'], 'expires_in_days' => 30])->assertCreated();
        $this->assertDatabaseHas('api_keys', ['organization_id' => $this->org->id, 'website_id' => $this->first->id, 'name' => 'Selected website key']);
    }
}
