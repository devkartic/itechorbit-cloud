<?php

namespace App\Providers;

use App\Access\Catalog;
use App\AI\Contracts\ChatModelProvider;
use App\AI\Contracts\EmbeddingProvider;
use App\AI\Contracts\VectorSearch;
use App\AI\Contracts\WebsiteVectorPurger;
use App\AI\Crawling\OwnershipFetcher;
use App\AI\Crawling\PinnedHttpsFetcher;
use App\AI\Crawling\PinnedOwnershipFetcher;
use App\AI\Crawling\PublicFetcher;
use App\AI\Providers\OllamaProvider;
use App\AI\Providers\QdrantVectorSearch;
use App\AI\Providers\QdrantWebsitePurger;
use App\AI\Rag\SiteWidget;
use App\Domain\Billing\Payments\PaymentGateway;
use App\Domain\Billing\Payments\UnavailableGateway;
use App\Models\Organization;
use App\Models\User;
use App\Services\Access;
use App\Support\InferenceContext;
use App\Support\TenantContext;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, UnavailableGateway::class);
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(InferenceContext::class);
        $this->app->bind(ChatModelProvider::class, OllamaProvider::class);
        $this->app->bind(EmbeddingProvider::class, OllamaProvider::class);
        $this->app->bind(VectorSearch::class, QdrantVectorSearch::class);
        $this->app->bind(WebsiteVectorPurger::class, QdrantWebsitePurger::class);
        $this->app->bind(PublicFetcher::class, PinnedHttpsFetcher::class);
        $this->app->bind(OwnershipFetcher::class, PinnedOwnershipFetcher::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Super admin governs platform permissions; tenant content never has a global bypass.
        Gate::define('administer-platform', fn (User $user): bool => app(Access::class)->platform($user, 'platform.view'));
        foreach (array_keys(Catalog::platform()) as $permission) {
            Gate::define($permission, fn (User $user): bool => app(Access::class)->platform($user, $permission));
        }
        foreach (array_keys(Catalog::organization()) as $permission) {
            Gate::define($permission, fn (User $user, Organization $organization): bool => app(Access::class)->organization($user, $organization, $permission));
        }
        View::composer('app', function (\Illuminate\View\View $view): void {
            $view->with('siteAssistantPublicId', app(SiteWidget::class)->publicId(request()));
        });
        TrustProxies::at(config('cloud.trusted_proxies'));
    }
}
