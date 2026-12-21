<?php

namespace App\Http\Controllers;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\SameOriginUrl;
use App\AI\Crawling\WebsiteCrawlPolicy;
use App\AI\Ingestion\WithdrawWebsiteKnowledge;
use App\Domain\Websites\WebsiteNames;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Services\Access;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteSettingsController extends Controller
{
    public function edit(Request $request, string $organization, string $website): Response
    {
        $org = OrganizationController::authorized($request, $organization, 'websites.update');
        $site = $org->websites()->findOrFail($website);
        $review = app(Access::class)->organization($request->user(), $org, 'knowledge.view', $site->id);

        return Inertia::render('WebsiteSettings', ['organization' => $org->only('id', 'name'),
            'website' => [...$site->only('id', 'name', 'origin'), 'excluded_paths' => $site->excluded_paths ?? []],
            'knowledgeUrl' => $review ? '/organizations/'.$org->id.'/manage/knowledge?product_website='.$site->id : null,
        ]);
    }

    public function update(Request $request, string $organization, string $website): RedirectResponse
    {
        $org = OrganizationController::authorized($request, $organization, 'websites.update');
        $site = $org->websites()->findOrFail($website);
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'excluded_paths' => ['present', 'array', 'max:50'], 'excluded_paths.*' => ['required', 'string', 'max:200']]);
        $paths = [];
        foreach ($data['excluded_paths'] as $path) {
            if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '*')) {
                throw ValidationException::withMessages(['excluded_paths' => 'Use paths such as /internal, one per line. URLs and wildcards are not allowed.']);
            }
            try {
                $url = SameOriginUrl::normalize($site->origin, $path);
            } catch (CrawlFailure) {
                throw ValidationException::withMessages(['excluded_paths' => 'Each exclusion must be a plain website path without query strings, fragments or encoded traversal.']);
            }
            if (str_contains($path, '#') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
                throw ValidationException::withMessages(['excluded_paths' => 'Fragments and dot-segment paths are not allowed.']);
            }
            $paths[] = '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');
        }
        DB::transaction(function () use ($org, $website, $data, $paths, $request): void {
            $current = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('websites.update', $current);
            $site = $current->websites()->whereKey($website)->lockForUpdate()->firstOrFail();
            $rulesChanged = ($site->excluded_paths ?? []) !== array_values(array_unique($paths));
            $name = app(WebsiteNames::class)->forOrganization($current, $data['name'], $site->id);
            $site->fill(['name' => $name, 'excluded_paths' => array_values(array_unique($paths))])->save();
            $current->chatbots()->where('website_id', $site->id)->update(['name' => mb_substr($site->name, 0, 87).' AI Assistant']);
            $sources = KnowledgeSource::where('organization_id', $current->id)->whereIn('chatbot_id', $current->chatbots()->where('website_id', $site->id)->select('id'))->where('kind', 'website')->get();
            if ($rulesChanged) {
                app(WithdrawWebsiteKnowledge::class)->invalidate($current, $sources->pluck('id')->all());
            }
            foreach ($sources as $source) {
                if (! app(WebsiteCrawlPolicy::class)->allows($site, (string) $source->canonical_url)) {
                    app(WithdrawWebsiteKnowledge::class)->invalidate($current, [$source->id], true);
                }
            }
            Audit::record($request->user(), $current, 'website.settings.updated', $site->id, ['excluded_path_count' => count($paths)]);
        }, 3);

        return back()->with('status', 'Website settings saved. Excluded pages cannot answer questions. Re-enable and resynchronize a page after removing its exclusion.');
    }
}
