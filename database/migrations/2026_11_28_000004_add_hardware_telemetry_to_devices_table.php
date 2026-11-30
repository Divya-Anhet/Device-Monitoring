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
            $table->string('model')->nullable()->after('platform');
            $table->unsignedTinyInteger('battery_level')->nullable()->after('serial_number'); // 0-100%
            $table->string('battery_status')->nullable()->after('battery_level'); // Charging, Discharging, AC Power, Full
            $table->string('ram_total')->nullable()->after('battery_status'); // e.g. "16 GB" or "16384 MB"
            $table->string('ram_used')->nullable()->after('ram_total'); // e.g. "7.4 GB"
            $table->string('storage_total')->nullable()->after('ram_used'); // e.g. "512 GB"
            $table->string('storage_used')->nullable()->after('storage_total'); // e.g. "198 GB"
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn([
                'model',
                'battery_level',
                'battery_status',
                'ram_total',
                'ram_used',
                'storage_total',
                'storage_used',
            ]);
        });
    }
};
