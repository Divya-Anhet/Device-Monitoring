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
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('device_uid')->unique()->index();
            $table->foreignId('employee_id')->constrained('employees')->onDelete('cascade');
            $table->string('name');
            $table->string('platform'); // windows, android
            $table->string('hardware_uuid')->nullable()->unique();
            $table->string('os_name')->nullable();
            $table->string('os_version')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('enrollment_token_hash')->nullable()->index();
            $table->timestamp('enrollment_token_expires_at')->nullable();
            $table->string('api_token_hash')->nullable()->index();
            $table->string('status')->default('pending'); // pending, enrolled, revoked
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
