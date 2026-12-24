<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->timestamp('exit_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->dropColumn('exit_confirmed_at');
        });
    }
};

