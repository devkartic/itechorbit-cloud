<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chatbots', function (Blueprint $t): void {
            // Retain pre-existing publication policy; newly customer-created drafts opt in.
            $t->boolean('requires_admin_approval')->default(false);
            $t->timestamp('admin_approved_at')->nullable();
            $t->foreignId('admin_approved_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Approval evidence is retained; use forward recovery.');
    }
};
