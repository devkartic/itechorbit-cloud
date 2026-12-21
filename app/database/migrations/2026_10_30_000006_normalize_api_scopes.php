<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_scopes', function (Blueprint $t): void {
            $t->string('code', 40)->primary();
        });
        foreach (['usage:read', 'chat:write', 'knowledge:read', 'knowledge:write'] as $code) {
            DB::table('api_scopes')->insert(['code' => $code]);
        }
        Schema::create('api_key_scopes', function (Blueprint $t): void {
            $t->foreignUlid('api_key_id')->constrained()->restrictOnDelete();
            $t->string('scope_code', 40);
            $t->foreign('scope_code')->references('code')->on('api_scopes')->restrictOnDelete();
            $t->primary(['api_key_id', 'scope_code']);
        });
        foreach (DB::table('api_keys')->get() as $key) {
            foreach (json_decode($key->scopes, true) as $scope) {
                if (! DB::table('api_scopes')->where('code', $scope)->exists()) {
                    throw new RuntimeException('Unknown existing API scope; review before cleanup.');
                }DB::table('api_key_scopes')->insert(['api_key_id' => $key->id, 'scope_code' => $scope]);
            }
        }
        Schema::table('api_keys', function (Blueprint $t): void {
            $t->dropColumn('scopes');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Scoped credential recovery requires a reviewed forward change.');
    }
};
