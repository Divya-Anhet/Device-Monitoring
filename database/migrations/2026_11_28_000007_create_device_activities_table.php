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
        Schema::create('device_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('client_event_id');
            $table->enum('type', [
                'login',
                'logout',
                'lock',
                'unlock',
                'app_focus',
                'idle_start',
                'idle_end',
            ]);
            $table->string('windows_username')->nullable();
            $table->string('app_name')->nullable();
            $table->string('process_name')->nullable();
            $table->string('window_title')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'client_event_id']);
            $table->index(['device_id', 'started_at']);
            $table->index(['device_id', 'type', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('device_activities');
    }
};
