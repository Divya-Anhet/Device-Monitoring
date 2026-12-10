<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->text('device_secret')->nullable()->after('api_token_hash');
            $table->unsignedInteger('offline_grace_seconds')->default(120)->after('device_secret');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['device_secret', 'offline_grace_seconds']);
        });
    }
};
