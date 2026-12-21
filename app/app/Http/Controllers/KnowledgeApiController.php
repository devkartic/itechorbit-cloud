<?php

namespace App\Http\Controllers;

use App\AI\Ingestion\ManualKnowledge;
use App\Models\ApiKey;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRevision;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeApiController extends Controller
{
    /** @return array{Organization, ApiKey} */
    private function context(Request $request): array
    {
        $tenant = $request->attributes->get('api.organization');
        $key = $request->attributes->get('api.key');
        abort_unless($tenant instanceof Organization && $key instanceof ApiKey, 401);

        return [$tenant, $key];
    }

    public function store(Request $request, ManualKnowledge $knowledge): JsonResponse
    {
        [$tenant, $key] = $this->context($request);
        $data = $request->validate(['chatbot_id' => ['required', 'ulid']]);
        $bot = $tenant->chatbots()->whereKey($data['chatbot_id'])->firstOrFail();
        $source = $knowledge->save($tenant, $key, $bot->id, $request->all());

        return response()->json(['object' => 'knowledge.source', ...$source->only('id', 'chatbot_id', 'title', 'kind', 'enabled', 'active_revision_id')], 201);
    }

    public function sync(Request $request, ManualKnowledge $knowledge): JsonResponse
    {
        [$tenant, $key] = $this->context($request);
        $data = $request->validate(['chatbot_id' => ['required', 'ulid'], 'source_id' => ['required', 'ulid']]);
        $bot = $tenant->chatbots()->whereKey($data['chatbot_id'])->firstOrFail();
        $revision = $knowledge->sync($tenant, $key, $bot->id, $data['source_id']);

        return response()->json(['object' => 'knowledge.sync', ...$revision->only('id', 'source_id', 'chatbot_id', 'status')], $revision->status === 'ready' ? 200 : 202);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        [$tenant, $key] = $this->context($request);
        $revision = KnowledgeRevision::where('organization_id', $tenant->id)->whereIn('chatbot_id', $tenant->chatbots()->when($key->website_id, fn ($q) => $q->where('website_id', $key->website_id))->select('id'))->whereKey($id)->firstOrFail();

        return response()->json(['object' => 'knowledge.sync', ...$revision->only('id', 'source_id', 'chatbot_id', 'status', 'failure_code', 'finished_at'),
            'chunks' => KnowledgeChunk::where('organization_id', $tenant->id)->where('chatbot_id', $revision->chatbot_id)->where('revision_id', $revision->id)->count()]);
    }
}
