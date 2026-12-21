<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_sources', function (Blueprint $table): void {
            $table->unsignedSmallInteger('indexed_units')->default(1);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Knowledge quota metadata is retained.');
    }
};
