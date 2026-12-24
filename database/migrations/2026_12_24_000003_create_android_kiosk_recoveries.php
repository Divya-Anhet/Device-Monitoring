<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_kiosk_recoveries', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained('android_management_enrollments', 'device_id')->cascadeOnDelete();
            $table->string('recovery_hash', 64);
            $table->foreignId('exited_version_id')->nullable()->constrained('android_policy_versions')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('android_kiosk_recoveries');
    }
};

