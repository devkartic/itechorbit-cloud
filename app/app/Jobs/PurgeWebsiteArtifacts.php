<?php

namespace App\Jobs;

use App\AI\Contracts\WebsiteVectorPurger;
use App\Models\PaymentSubmission;
use App\Models\WebsiteCleanupTask;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PurgeWebsiteArtifacts implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 210;

    public int $uniqueFor = 600;

    public function __construct(public string $taskId) {}

    public function uniqueId(): string
    {
        return $this->taskId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(WebsiteVectorPurger $vectors): void
    {
        $task = WebsiteCleanupTask::find($this->taskId);
        if (! $task) {
            return;
        }
        if ($task->available_at->isFuture()) {
            $this->release(max(1, (int) now()->diffInSeconds($task->available_at)));

            return;
        }
        $task->increment('attempts');
        $task->update(['available_at' => now()->addMinutes(5)]);
        $payload = $task->payload;
        try {
            foreach ($payload['vectors'] as $collection => $ids) {
                foreach (array_chunk($ids, 200) as $chunk) {
                    $vectors->purge($task->organization_id, $collection, $chunk);
                }
            }
            foreach ($payload['files'] as $path) {
                if (! str_starts_with($path, 'organizations/'.$task->organization_id.'/payments/') || str_contains($path, '..')) {
                    throw new RuntimeException('Invalid scoped cleanup path.');
                }
                if (! PaymentSubmission::where('evidence_path', $path)->exists() && Storage::disk('local')->exists($path) && ! Storage::disk('local')->delete($path)) {
                    throw new RuntimeException('File cleanup unavailable.');
                }
            }
            $task->delete();
        } catch (\Throwable) {
            throw new RuntimeException('Website artifact cleanup is temporarily unavailable; the durable task will retry.');
        }
    }
}
