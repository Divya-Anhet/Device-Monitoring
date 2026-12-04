<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->boolean('admin_locked')->default(false)->after('locked_state');
            $table->timestamp('admin_locked_at')->nullable()->after('admin_locked');
            $table->foreignId('admin_locked_by')->nullable()->after('admin_locked_at')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_locked_by');
            $table->dropColumn(['admin_locked', 'admin_locked_at']);
        });
    }
};
