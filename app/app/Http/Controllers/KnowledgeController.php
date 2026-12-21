<?php

namespace App\Http\Controllers;

use App\AI\Crawling\RequestWebsiteSync;
use App\AI\Ingestion\ManualKnowledge;
use App\AI\Ingestion\PdfKnowledge;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class KnowledgeController extends Controller
{
    public function __construct(private ManualKnowledge $knowledge) {}

    public function index(Request $request, string $organization, string $chatbot): Response
    {
        $tenant = OrganizationController::authorized($request, $organization);
        $bot = $tenant->chatbots()->whereKey($chatbot)->firstOrFail();
        $reference = null;
        if ($request->filled('revision')) {
            $data = $request->validate(['source' => ['required', 'ulid'], 'revision' => ['required', 'ulid']]);
            KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)
                ->whereKey($data['source'])->where('enabled', true)->where('active_revision_id', $data['revision'])->firstOrFail();
            $revision = KnowledgeRevision::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)
                ->where('source_id', $data['source'])->whereKey($data['revision'])->where('status', 'ready')->firstOrFail();
            $reference = ['title' => $revision->title, 'excerpts' => KnowledgeChunk::where('organization_id', $tenant->id)
                ->where('chatbot_id', $bot->id)->where('revision_id', $revision->id)->orderBy('position')->pluck('text')];
        }
        $query = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id);
        if ($request->filled('source')) {
            $query->whereKey($request->validate(['source' => ['required', 'ulid']])['source']);
        }
        $page = $query->select('pro_ac_knowledge_sources.*')->addSelect(['latest_revision_id' => KnowledgeRevision::select('id')
            ->whereColumn('source_id', 'pro_ac_knowledge_sources.id')->whereColumn('organization_id', 'pro_ac_knowledge_sources.organization_id')
            ->whereColumn('chatbot_id', 'pro_ac_knowledge_sources.chatbot_id')->orderByDesc('id')->limit(1)])
            ->orderBy('created_at')->paginate(20)->withQueryString();
        $sources = $page->getCollection();
        $revisions = KnowledgeRevision::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)
            ->whereIn('id', $sources->pluck('latest_revision_id')->filter())->get()->keyBy('id');

        return Inertia::render('Knowledge', [
            'organization' => $tenant->only('id', 'name'), 'chatbot' => $bot->only('id', 'name'),
            'canManage' => Gate::allows('knowledge', $tenant), 'aiEnabled' => (bool) config('ai.enabled'),
            'reference' => $reference,
            'pagination' => ['next' => $page->nextPageUrl(), 'previous' => $page->previousPageUrl(), 'total' => $page->total()],
            'sources' => $sources->map(function (KnowledgeSource $source) use ($revisions): array {
                $latest = $revisions->get($source->getAttribute('latest_revision_id'));

                return [...$source->only('id', 'title', 'kind', 'body', 'enabled', 'active_revision_id', 'updated_at'),
                    'revision' => $latest?->only('id', 'status', 'failure_code', 'finished_at', 'lease_expires_at')];
            }),
        ]);
    }

    public function store(Request $request, string $organization, string $chatbot): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        $this->knowledge->save($tenant, $request->user(), $chatbot, $request->all());

        return back()->with('status', 'Knowledge saved. Index it when you are ready.');
    }

    public function update(Request $request, string $organization, string $chatbot, string $source): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        $this->knowledge->save($tenant, $request->user(), $chatbot, $request->all(), $source);

        return back()->with('status', 'Changes saved. The last successful index stays available until a new sync succeeds.');
    }

    public function enabled(Request $request, string $organization, string $chatbot, string $source): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->knowledge->setEnabled($tenant, $request->user(), $chatbot, $source, (bool) $data['enabled']);

        return back()->with('status', $data['enabled'] ? 'Source enabled.' : 'Source disabled. Its history is preserved.');
    }

    public function sync(Request $request, string $organization, string $chatbot, string $source): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        $record = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $chatbot)->findOrFail($source);
        if ($record->kind === 'website') {
            app(RequestWebsiteSync::class)->queue($tenant, $chatbot, $request->user());

            return back()->with('status', 'Website synchronization queued. Public-page rules will be checked before indexing.');
        }
        $revision = $this->knowledge->sync($tenant, $request->user(), $chatbot, $source);

        return back()->with('status', $revision->status === 'ready' ? 'Knowledge is already up to date.' : 'Knowledge sync queued.');
    }

    public function pdf(Request $request, string $organization, string $chatbot, PdfKnowledge $pdf): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'knowledge');
        $data = $request->validate(['title' => ['required', 'string', 'max:120'], 'pdf' => ['required', 'file', 'max:2048', 'mimetypes:application/pdf']]);
        $pdf->upload($tenant, $request->user(), $chatbot, $data['title'], $request->file('pdf'));

        return back()->with('status', 'PDF text extracted and saved privately. Index the source when ready.');
    }
}
