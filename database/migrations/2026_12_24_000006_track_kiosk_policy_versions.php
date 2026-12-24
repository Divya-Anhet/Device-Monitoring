<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->foreignId('lease_version_id')->nullable()->constrained('android_policy_versions')->nullOnDelete();
        });
        Schema::table('android_policy_versions', function (Blueprint $table) {
            $table->unsignedInteger('restored_from_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('android_policy_versions', function (Blueprint $table) {
            $table->dropColumn('restored_from_version');
        });
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lease_version_id');
        });
    }
};
