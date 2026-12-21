<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Rename only the product's shipped defaults; operator branding and
        // historical commercial snapshots retain their original values.
        DB::table('products')->where('code', 'ai-chatbot')->whereIn('name', ['AI Chatbot', 'iTechOrbit AI Chatbot'])
            ->update(['name' => 'iTechOrbit AI Assistant']);
    }

    public function down(): void
    {
        throw new RuntimeException('Product display names are retained; use an explicit forward change.');
    }
};
