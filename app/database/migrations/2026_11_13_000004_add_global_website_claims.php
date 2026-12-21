<?php

use App\Domain\Websites\WebsiteHost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(['code' => 'platform.websites.claims.review'], ['scope' => 'platform', 'label' => 'Review disputed global website ownership claims']);
        Schema::table('websites', function (Blueprint $t): void {
            $t->string('canonical_host', 253)->nullable()->index();
            $t->unsignedBigInteger('verification_attempt')->default(0);
            $t->timestamp('verification_challenge_expires_at')->nullable();
            $t->timestamp('verification_consumed_at')->nullable();
            $t->timestamp('claim_proven_at')->nullable();
            $t->timestamp('claim_proof_expires_at')->nullable();
            $t->timestamp('verification_next_check_at')->nullable()->index();
        });
        Schema::create('website_claims', function (Blueprint $t): void {
            $t->string('hostname', 253)->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignUlid('website_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('status', 16)->default('released');
            $t->unsignedInteger('revision')->default(0);
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamp('last_failed_at')->nullable();
            $t->unsignedInteger('failures')->default(0);
            $t->json('legacy_websites')->nullable();
            $t->timestamps();
        });
        Schema::create('website_claim_transfers', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('hostname', 253);
            $t->foreign('hostname')->references('hostname')->on('website_claims')->restrictOnDelete();
            $t->foreignUlid('from_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $t->foreignUlid('to_organization_id')->constrained('organizations')->restrictOnDelete();
            $t->foreignUlid('target_website_id')->nullable()->constrained('websites')->nullOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('claim_revision');
            $t->string('status', 24)->default('pending');
            $t->timestamp('review_after');
            $t->timestamp('expires_at');
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('disputed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('review_reason', 500)->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->index(['hostname', 'status']);
        });
        // Preserve every old field. No draft reserves a hostname and no conflict is resolved by row order.
        $groups = [];
        DB::table('websites')->orderBy('id')->chunkById(100, function ($sites) use (&$groups): void {
            foreach ($sites as $site) {
                if ($site->verification_token !== null) {
                    DB::table('websites')->where('id', $site->id)->update(['verification_challenge_expires_at' => now()->addHours(48), 'verification_next_check_at' => now()]);
                }
                try {
                    $host = WebsiteHost::hostname($site->origin);
                    DB::table('websites')->where('id', $site->id)->update(['canonical_host' => $host]);
                    if ($site->verified_at) {
                        $groups[$host][] = $site;
                    }
                } catch (ValidationException) {
                    // Invalid legacy origins remain untouched, cannot receive a claim, and are reported by the audit.
                }
            }
        });
        foreach ($groups as $host => $sites) {
            $single = count($sites) === 1 ? $sites[0] : null;
            DB::table('website_claims')->insert(['hostname' => $host, 'organization_id' => $single?->organization_id,
                'website_id' => $single?->id, 'status' => $single ? ($single->verification_expires_at && $single->verification_expires_at > now()->toDateTimeString() ? 'active' : 'suspended') : 'conflict',
                'revision' => 1, 'verified_at' => $single?->verified_at, 'expires_at' => $single?->verification_expires_at,
                'legacy_websites' => $single ? null : json_encode(array_map(fn ($site) => ['website_id' => $site->id, 'organization_id' => $site->organization_id], $sites)),
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Website ownership and transfer history require reviewed forward recovery.');
    }
};
