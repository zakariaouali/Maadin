<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "A partir de": the price is only where it starts; the final price is
        // agreed with the seller instead of being ordered from the cart
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('price_is_from')->default(false)->after('price_max');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('price_is_from');
        });
    }
};
