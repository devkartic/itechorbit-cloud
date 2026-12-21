<?php

namespace App\AI\Ingestion;

use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\User;
use App\Services\Access;
use App\Services\Audit;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class PdfKnowledge
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function upload(Organization $tenant, User $actor, string $botId, string $title, UploadedFile $file): KnowledgeSource
    {
        $this->authorize($tenant, $actor, $botId);
        $tenant->chatbots()->whereKey($botId)->firstOrFail();
        $this->subscriptions->forBot($tenant, $botId);
        if (! $file->isValid() || $file->getSize() > 2 * 1024 * 1024 || $file->getMimeType() !== 'application/pdf'
            || ! preg_match('/^.{1,120}$/usD', trim($title))) {
            throw ValidationException::withMessages(['pdf' => 'Upload a valid PDF up to 2 MiB with a title of at most 120 characters.']);
        }
        $bytes = file_get_contents($file->getRealPath());
        if ($bytes === false || ! str_starts_with($bytes, '%PDF-') || preg_match('/\/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|Encrypt)\b/', $bytes)) {
            throw ValidationException::withMessages(['pdf' => 'Encrypted or active-content PDFs are not supported.']);
        }
        $directory = sys_get_temp_dir().'/itoc-pdf-'.bin2hex(random_bytes(16));
        mkdir($directory, 0700);
        $path = $directory.'/input.pdf';
        file_put_contents($path, $bytes);
        chmod($path, 0600);
        $disabled = ['exec', 'system', 'passthru', 'shell_exec', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork', 'dl', 'putenv', 'ini_set',
            'curl_init', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server', 'socket_create',
            'mail', 'symlink', 'link', 'file_put_contents', 'fopen', 'fwrite', 'mkdir', 'chmod', 'unlink', 'rename'];
        // PHP_BINARY is php-fpm during HTTP uploads. Find the CLI executable
        // explicitly so the restricted extractor also works inside the FPM image.
        $php = (new PhpExecutableFinder)->find(false);
        if ($php === false) {
            @unlink($path);
            @rmdir($directory);
            throw ValidationException::withMessages(['pdf' => 'The private PDF extractor is unavailable on this server.']);
        }
        $process = new Process([$php, '-d', 'memory_limit=96M', '-d', 'max_execution_time=10', '-d', 'allow_url_fopen=0',
            '-d', 'allow_url_include=0', '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'opcache.enable_cli=0', '-d', 'ffi.enable=0',
            '-d', 'open_basedir='.base_path('vendor').PATH_SEPARATOR.base_path('bin').PATH_SEPARATOR.$directory,
            '-d', 'disable_functions='.implode(',', $disabled), base_path('bin/extract-pdf.php'), $path], $directory,
            array_fill_keys(array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]), false));
        $process->setTimeout(15);
        try {
            $process->run();
            if (! $process->isSuccessful() || strlen($process->getOutput()) > 50000) {
                throw new \RuntimeException;
            }
            $parsed = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($parsed) || ! is_string($parsed['text'] ?? null) || mb_strlen($parsed['text']) > 8000 || trim($parsed['text']) === '') {
                throw new \RuntimeException;
            }
        } catch (Throwable) {
            throw ValidationException::withMessages(['pdf' => 'The PDF could not be safely parsed. Use a text PDF with at most 10 pages and 8,000 extracted characters. Scanned images are not supported.']);
        } finally {
            // Only this request's exclusive temporary input is removed; customer
            // knowledge/history and original external files are never deleted.
            @unlink($path);
            @rmdir($directory);
        }

        return DB::transaction(function () use ($tenant, $actor, $botId, $title, $parsed): KnowledgeSource {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $this->authorize($tenant, $actor, $botId);
            $subscription = $this->subscriptions->forBot($tenant, $botId);
            if (KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $botId)->where('enabled', true)->sum('indexed_units') + $parsed['pages'] > $subscription->limits['indexed_pages']) {
                throw ValidationException::withMessages(['pdf' => 'Knowledge source allowance reached.']);
            }
            $source = KnowledgeSource::create(['organization_id' => $tenant->id, 'chatbot_id' => $botId, 'title' => trim($title),
                'kind' => 'pdf', 'indexed_units' => $parsed['pages'], 'body' => $parsed['text'], 'content_hash' => hash('sha256', trim($title)."\npdf\n".$parsed['text'])]);
            Audit::record($actor, $tenant, 'knowledge.pdf_extracted', $source->id);

            return $source;
        }, 3);
    }

    private function authorize(Organization $tenant, User $actor, string $botId): void
    {
        $actor = $actor->fresh();
        if (! $actor || ! app(Access::class)->organization($actor, $tenant, 'knowledge', app(ProductWebsite::class)->botWebsite($tenant, $botId))) {
            throw new AuthorizationException('Organization knowledge permission required.');
        }
    }
}
