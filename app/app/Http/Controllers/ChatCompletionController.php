<?php

namespace App\Http\Controllers;

use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\Models\ApiKey;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ChatCompletionController extends Controller
{
    public function __invoke(Request $request, CompletionService $service): JsonResponse
    {
        $requestId = (string) Str::uuid();
        if (array_diff(array_keys($request->all()), ['model', 'messages', 'chatbot_id', 'stream']) !== []) {
            return response()->json(['error' => ['code' => 'unsupported_parameter', 'type' => 'invalid_request_error',
                'message' => 'Unsupported completion parameter.', 'request_id' => $requestId]], 422)->header('X-Request-ID', $requestId);
        }
        $data = $request->validate(['model' => ['required', 'in:'.config('ai.public_model')], 'chatbot_id' => ['required', 'ulid'],
            'stream' => ['sometimes', 'in:0,false'], 'messages' => ['required', 'array', 'size:1'],
            'messages.0' => ['required', 'array:role,content'], 'messages.0.role' => ['required', 'in:user'],
            'messages.0.content' => ['required', 'string', 'max:2000']]);
        $tenant = $request->attributes->get('api.organization');
        $key = $request->attributes->get('api.key');
        abort_unless($tenant instanceof Organization && $key instanceof ApiKey, 401);
        // Lookup precedes AI configuration checks; foreign chatbot IDs always return 404.
        $bot = $tenant->chatbots()->whereKey($data['chatbot_id'])->firstOrFail();
        try {
            $result = $service->complete($tenant, $bot->id, $key->id, (string) $request->header('Idempotency-Key'), $data['messages'][0]['content']);

            return response()->json($result)->header('X-Request-ID', $requestId);
        } catch (CompletionError $error) {
            $response = response()->json(['error' => ['code' => $error->errorCode, 'type' => $error->httpStatus === 422 ? 'invalid_request_error' : 'request_error',
                'message' => $error->getMessage(), 'request_id' => $requestId]], $error->httpStatus)->header('X-Request-ID', $requestId);
            if ($error->httpStatus === 429) {
                $response->header('Retry-After', $error->errorCode === 'quota_exceeded' ? '3600' : '10');
            }

            return $response;
        }
    }

    public function models(): JsonResponse
    {
        return response()->json(['object' => 'list', 'data' => config('ai.enabled') && trim((string) config('ai.chat_model')) !== ''
            ? [['id' => config('ai.public_model'), 'object' => 'model', 'created' => 0, 'owned_by' => 'itechorbit']] : []]);
    }
}
