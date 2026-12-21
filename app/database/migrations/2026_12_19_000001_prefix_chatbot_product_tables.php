<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'chatbots',
        'knowledge_sources',
        'knowledge_revisions',
        'knowledge_chunks',
        'website_syncs',
        'chat_completions',
        'widget_sessions',
        'ai_inference_runs',
    ];

    public function up(): void
    {
        $this->renameTables(true);
    }

    public function down(): void
    {
        $this->renameTables(false);
    }

    private function renameTables(bool $prefix): void
    {
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $renames = array_map(function (string $table) use ($prefix, $grammar): string {
            $prefixed = 'pro_ac_'.$table;

            return $grammar->wrapTable($prefix ? $table : $prefixed).' TO '.$grammar->wrapTable($prefix ? $prefixed : $table);
        }, self::TABLES);

        // MariaDB renames the complete set atomically and retains foreign keys,
        // indexes and rows. Keep historical migrations intact for existing installs.
        $connection->statement('RENAME TABLE '.implode(', ', $renames));
    }
};
