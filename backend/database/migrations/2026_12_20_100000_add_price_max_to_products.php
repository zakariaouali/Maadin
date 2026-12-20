<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Optional upper price: when set, the product shows "price to price_max"
        // and is agreed with the seller instead of being ordered from the cart
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('price_max', 10, 2)->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('price_max');
        });
    }
};
