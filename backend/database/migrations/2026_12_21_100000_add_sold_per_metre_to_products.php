<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Products sold by length: the price is per metre and the customer
        // chooses a whole number of metres (the quantity)
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('sold_per_metre')->default(false)->after('is_made_to_order');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('sold_per_metre');
        });
    }
};
