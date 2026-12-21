<?php

namespace App\Jobs;

use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\Models\Organization;
use App\Models\VisitorChatRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AnswerVisitor implements ShouldQueue
{
    use Queueable;

    public int $tries = 100;

    public int $timeout = 160;

    public function __construct(public string $requestId)
    {
        $this->onConnection('redis');
        $this->onQueue('chat');
    }

    public function handle(CompletionService $service): void
    {
        $request = VisitorChatRequest::find($this->requestId);
        if (! $request || in_array($request->status, ['completed', 'failed'])) {
            return;
        }
        if ($request->expires_at->isPast() || ($request->status === 'queued' && $request->created_at->lt(now()->subSeconds(240)))) {
            $request->update(['status' => 'failed']);

            return;
        }
        $lock = Cache::lock('visitor-chat-worker', 180);
        if (! $lock->get()) {
            $this->release(3);

            return;
        }
        try {
            $request->update(['status' => 'processing', 'expires_at' => now()->addSeconds(170)]);
            $result = $service->complete(Organization::findOrFail($request->organization_id), $request->chatbot_id, '', 'visitor.'.$request->id.'.'.$request->generation_attempt, $request->question, $request->widget_session_id);
            $request->update(['status' => 'completed', 'result' => $result]);
        } catch (CompletionError $error) {
            if ($error->errorCode === 'generation_busy' && $request->expires_at->isFuture()) {
                $request->increment('generation_attempt');
                $request->update(['status' => 'queued', 'expires_at' => $request->created_at->copy()->addSeconds(240)]);
                $this->release(3);
            } else {
                Log::warning('Visitor answer failed', ['request_id' => $request->id, 'code' => $error->errorCode]);
                $request->update(['status' => 'failed']);
            }
        } catch (\Throwable $error) {
            Log::warning('Visitor answer failed', ['request_id' => $request->id, 'code' => 'worker_exception', 'exception_type' => $error::class]);
            $request->update(['status' => 'failed']);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        VisitorChatRequest::whereKey($this->requestId)->whereIn('status', ['queued', 'processing'])->update(['status' => 'failed']);
    }
}
