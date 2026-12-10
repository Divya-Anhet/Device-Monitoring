<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('zone', 120)->nullable();
            $table->string('location', 120)->nullable();
            $table->char('browser_token_hash', 64)->nullable();
        });

        Schema::create('device_browser_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('event_id');
            $table->string('type', 8);
            $table->text('url')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_extension')->nullable();
            $table->dateTime('occurred_at');
            $table->unique(['device_id', 'event_id']);
            $table->index(['device_id', 'type', 'occurred_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_browser_events');

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['zone', 'location', 'browser_token_hash']);
        });
    }
};
