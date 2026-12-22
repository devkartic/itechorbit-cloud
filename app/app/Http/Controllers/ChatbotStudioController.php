<?php

namespace App\Http\Controllers;

use App\AI\Crawling\WebsiteSyncProgress;
use App\AI\Rag\ChatbotReadiness;
use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\AI\Rag\PreviewAccess;
use App\Services\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ChatbotStudioController extends Controller
{
    public function show(Request $request, ChatbotReadiness $readiness, PreviewAccess $preview): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $access = app(Access::class);
        abort_unless($access->organization($request->user(), $org, 'chatbots.view'), 403);
        $bot = $org->chatbots()->whereKey((string) $request->route('chatbot'))->firstOrFail();
        $permissions = collect(['chatbots.update', 'chatbots.publish', 'knowledge.view', 'knowledge.sync', 'websites.view', 'websites.update', 'subscriptions.view', 'conversations.view'])
            ->mapWithKeys(fn (string $code): array => [$code => $access->organization($request->user(), $org, $code)])->all();

        return Inertia::render('ChatbotStudio', [
            'organization' => $org->only('id', 'name'),
            'chatbot' => [...$bot->only('id', 'public_id', 'welcome_message', 'brand_color', 'status', 'support_url'), 'name' => $bot->displayName()],
            'website' => $org->websites()->findOrFail($bot->website_id)->only('id', 'name', 'origin'),
            'syncProgress' => $permissions['knowledge.view'] ? app(WebsiteSyncProgress::class)->inspect($org, $bot) : null,
            'readiness' => $readiness->inspect($org, $bot, $permissions['knowledge.view']),
            'crawlingEnabled' => (bool) config('ai.crawling_enabled'),
            'permissions' => $permissions, 'canPreview' => $preview->allows($request->user(), $org),
            'embedCode' => '<script src="'.rtrim((string) config('app.url'), '/').'/widget/v1/assistant.js?v=20261222" data-assistant-id="'.$bot->public_id.'" defer></script>',
        ]);
    }

    public function preview(Request $request, CompletionService $service, PreviewAccess $preview): JsonResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        abort_unless($preview->allows($request->user(), $org), 403);
        $bot = $org->chatbots()->whereKey((string) $request->route('chatbot'))->firstOrFail();
        $data = $request->validate(['message' => ['required', 'string', 'max:2000'], 'request_id' => ['required', 'uuid']]);
        try {
            $result = $service->complete($org, $bot->id, '', 'preview.'.$request->user()->id.'.'.$data['request_id'],
                $data['message'], previewUserId: (string) $request->user()->id);

            return response()->json(['id' => $result['id'], 'message' => $result['choices'][0]['message']['content'],
                'evidence' => $result['itechorbit']['evidence'], 'sources' => $result['itechorbit']['sources'],
                'response_units' => $result['itechorbit']['response_units']])->header('Cache-Control', 'no-store');
        } catch (CompletionError $error) {
            return response()->json(['message' => $error->getMessage(), 'code' => $error->errorCode], $error->httpStatus)
                ->header('Cache-Control', 'no-store');
        }
    }
}
