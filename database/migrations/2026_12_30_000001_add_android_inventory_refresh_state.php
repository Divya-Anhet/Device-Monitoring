<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('android_management_enrollments', function (Blueprint $table) {
            $table->timestamp('inventory_synced_at')->nullable();
            $table->uuid('inventory_refresh_id')->nullable();
            $table->timestamp('inventory_refresh_requested_at')->nullable();
            $table->timestamp('inventory_refresh_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('android_management_enrollments', function (Blueprint $table) {
            $table->dropColumn(['inventory_synced_at', 'inventory_refresh_id', 'inventory_refresh_requested_at', 'inventory_refresh_completed_at']);
        });
    }
};
