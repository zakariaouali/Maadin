<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('customer','seller','admin','supervisor') NOT NULL DEFAULT 'customer'");

        Schema::table('users', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        // Supervisors have no other role to fall back to safely: close those accounts
        DB::table('users')->where('role', 'supervisor')->update(['role' => 'customer', 'status' => 'suspended']);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });

        DB::statement("ALTER TABLE users MODIFY role ENUM('customer','seller','admin') NOT NULL DEFAULT 'customer'");
    }
};
