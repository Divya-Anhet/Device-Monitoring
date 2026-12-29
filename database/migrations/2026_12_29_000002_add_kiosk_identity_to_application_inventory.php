<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_installed_applications', function (Blueprint $table) {
            $table->json('kiosk_identity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_installed_applications', fn (Blueprint $table) => $table->dropColumn('kiosk_identity'));
    }
};
