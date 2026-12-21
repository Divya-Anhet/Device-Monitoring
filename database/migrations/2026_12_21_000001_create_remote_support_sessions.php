<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('rustdesk_peer_id', 32)->nullable()->unique();
        });

        Schema::create('remote_support_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('scope', 64);
            $table->string('peer_id', 32);
            $table->string('status', 20);
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('handed_off_at')->nullable();
            $table->string('provider_connection_key', 64)->nullable()->unique();
            $table->string('controller_peer_id', 32)->nullable();
            $table->timestamp('provider_started_at')->nullable();
            $table->timestamp('provider_ended_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'status', 'expires_at'], 'remote_support_device_open');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remote_support_sessions');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropUnique(['rustdesk_peer_id']);
            $table->dropColumn('rustdesk_peer_id');
        });
    }
};
