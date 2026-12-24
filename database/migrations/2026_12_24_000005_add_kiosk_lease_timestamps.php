<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->timestamp('lease_issued_at')->nullable()->after('exit_confirmed_at');
            $table->timestamp('lease_expires_at')->nullable()->after('lease_issued_at');
        });
    }

    public function down(): void
    {
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->dropColumn(['lease_issued_at', 'lease_expires_at']);
        });
    }
};
