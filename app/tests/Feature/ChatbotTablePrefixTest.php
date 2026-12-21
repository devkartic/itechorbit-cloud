<?php

namespace Tests\Feature;

use App\Models\Chatbot;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Website;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatbotTablePrefixTest extends TestCase
{
    public function test_rename_preserves_existing_rows_foreign_keys_and_shared_tables(): void
    {
        // Real DDL must run outside RefreshDatabase's transaction, in the
        // isolated MariaDB schema enforced by tests/bootstrap.php.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        try {
            $org = Organization::create(['name' => 'Prefix migration fixture']);
            $site = Website::create(['organization_id' => $org->id, 'name' => 'Fixture', 'origin' => 'https://prefix.example.test']);
            $bot = Chatbot::create(['organization_id' => $org->id, 'website_id' => $site->id, 'public_id' => (string) Str::ulid(), 'welcome_message' => 'Welcome']);
            $source = KnowledgeSource::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id, 'title' => 'Retained knowledge', 'kind' => 'text', 'body' => 'Preserve this content', 'content_hash' => hash('sha256', 'Preserve this content')]);
            $tables = ['chatbots', 'knowledge_sources', 'knowledge_revisions', 'knowledge_chunks', 'website_syncs', 'chat_completions', 'widget_sessions', 'ai_inference_runs'];
            $snapshot = [];
            foreach ($tables as $table) {
                $snapshot[$table] = DB::table('pro_ac_'.$table)->orderBy('id')->get()->toJson();
            }
            $migration = require database_path('migrations/2026_12_19_000001_prefix_chatbot_product_tables.php');
            $migration->down();
            foreach ($tables as $table) {
                $this->assertFalse(Schema::hasTable('pro_ac_'.$table));
                $this->assertSame($snapshot[$table], DB::table($table)->orderBy('id')->get()->toJson());
            }
            $migration->up();
            foreach ($tables as $table) {
                $this->assertFalse(Schema::hasTable($table));
                $this->assertSame($snapshot[$table], DB::table('pro_ac_'.$table)->orderBy('id')->get()->toJson());
                foreach (Schema::getForeignKeys('pro_ac_'.$table) as $foreign) {
                    $this->assertNotContains($foreign['foreign_table'], $tables);
                }
            }
            $this->assertSame($site->id, $bot->fresh()->website->id);
            $this->assertSame($source->body, $source->fresh()->body);
            $this->assertDatabaseHas('organizations', ['id' => $org->id]);
            $this->assertDatabaseHas('websites', ['id' => $site->id]);

            // The retained source must still prevent deleting its parent bot.
            $this->expectException(QueryException::class);
            $bot->delete();
        } finally {
            RefreshDatabaseState::$migrated = false;
        }
    }
}
