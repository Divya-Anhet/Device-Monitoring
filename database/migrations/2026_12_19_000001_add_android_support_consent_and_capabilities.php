<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_support_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // Zero represents a legacy device with no recorded assignment.
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedInteger('version');
            $table->timestamp('accepted_at');
            $table->unique(['device_id', 'employee_id', 'assignment_id', 'version'], 'device_support_consent_scope');
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->json('capabilities')->nullable();
        });

        Schema::table('screen_sessions', function (Blueprint $table) {
            $table->timestamp('awaiting_consent_at')->nullable();
            $table->foreignId('support_consent_id')->nullable()->constrained('device_support_consents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('screen_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('support_consent_id');
            $table->dropColumn('awaiting_consent_at');
        });
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn('capabilities'));
        Schema::dropIfExists('device_support_consents');
    }
};
