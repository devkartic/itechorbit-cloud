<?php

use App\Domain\Plans\ProductCatalog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ProductCatalog::class)->seed();
    }

    public function down(): void
    {
        // Catalog relationships are retained; reverting code must not erase grants.
    }
};
