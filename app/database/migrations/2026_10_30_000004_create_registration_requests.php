<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('workspace_menus')->insert(['key' => 'registration', 'label' => 'Organization registration', 'position' => 24, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('organizations', function (Blueprint $t): void {
            $t->string('contact_email')->nullable();
        });
        Schema::create('organization_registration_requests', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignUlid('access_invitation_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignUlid('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('state', 24)->default('owner_invited');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Registration history is retained.');
    }
};
