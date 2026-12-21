<?php

use App\Http\Controllers\ChatCompletionController;
use App\Http\Controllers\KnowledgeApiController;
use App\Http\Controllers\UsageController;
use App\Http\Middleware\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => 'iTechOrbit Cloud API', 'version' => 'v1',
    'private_api' => ['status' => 'usage_available', 'authentication' => 'bearer', 'scopes' => ['usage:read', 'chat:write', 'knowledge:read', 'knowledge:write'], 'chat_enabled' => (bool) config('ai.enabled')],
]))->name('api.discovery');
Route::get('/usage', UsageController::class)->middleware(AuthenticateApiKey::class)->name('api.usage');
Route::get('/models', [ChatCompletionController::class, 'models'])->middleware(AuthenticateApiKey::class.':chat:write');
Route::post('/chat/completions', ChatCompletionController::class)->middleware(AuthenticateApiKey::class.':chat:write');
Route::post('/knowledge/sources', [KnowledgeApiController::class, 'store'])->middleware(AuthenticateApiKey::class.':knowledge:write');
Route::post('/knowledge/sync', [KnowledgeApiController::class, 'sync'])->middleware([AuthenticateApiKey::class.':knowledge:write', 'throttle:knowledge-api-sync']);
Route::get('/knowledge/syncs/{id}', [KnowledgeApiController::class, 'status'])->middleware(AuthenticateApiKey::class.':knowledge:read');
