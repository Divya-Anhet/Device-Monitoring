<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('consent_type', ['monitoring', 'screen_view', 'remote_control']);
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('accepted_at');
            $table->string('ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'consent_type', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_consents');
    }
};
