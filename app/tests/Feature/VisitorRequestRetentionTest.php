<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitorRequestRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_crosses_batch_boundary_and_preserves_recent_requests(): void
    {
        $this->freezeTime();
        $rows = [];
        for ($i = 0; $i < 502; $i++) {
            $rows[] = [
                'id' => (string) Str::ulid(), 'organization_id' => (string) Str::ulid(),
                'chatbot_id' => (string) Str::ulid(), 'widget_session_id' => (string) Str::ulid(),
                'request_key' => (string) $i, 'question' => 'synthetic retention fixture',
                'status' => 'queued', 'expires_at' => now()->addMinute(),
                'created_at' => now()->subHours(2),
                'updated_at' => $i < 501 ? now()->subHours(2) : now()->subHour(),
            ];
        }
        DB::table('pro_ac_visitor_chat_requests')->insert($rows);

        $this->artisan('cloud:prune-visitor-requests')->assertSuccessful();

        $this->assertDatabaseCount('pro_ac_visitor_chat_requests', 1);
        $this->assertDatabaseHas('pro_ac_visitor_chat_requests', ['id' => $rows[501]['id']]);
        $this->artisan('cloud:prune-visitor-requests')->assertSuccessful();
        $this->assertDatabaseCount('pro_ac_visitor_chat_requests', 1);
    }
}
