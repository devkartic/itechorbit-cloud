<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pro_ac_visitor_chat_requests', function (Blueprint $table): void {
            $table->index(['updated_at', 'id'], 'visitor_request_retention');
        });
    }

    public function down(): void
    {
        Schema::table('pro_ac_visitor_chat_requests', function (Blueprint $table): void {
            $table->dropIndex('visitor_request_retention');
        });
    }
};
