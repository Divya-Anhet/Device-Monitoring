<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('platform', 20);
            $table->json('settings');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('policy_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_profile_id')->constrained('policy_profiles')->cascadeOnDelete();
            $table->string('target_type', 20); // device, employee, zone, location
            $table->unsignedBigInteger('target_id');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['policy_profile_id', 'target_type', 'target_id'], 'policy_assign_unique');
            $table->index(['target_type', 'target_id']);
        });

        Schema::create('device_policy_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->foreignId('policy_profile_id')->constrained('policy_profiles')->cascadeOnDelete();
            $table->unsignedInteger('applied_version');
            $table->string('status', 20); // applied, partial, failed
            $table->json('setting_results')->nullable();
            $table->timestamp('reported_at');
            $table->timestamps();

            $table->unique(['device_id', 'policy_profile_id'], 'device_policy_status_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_policy_statuses');
        Schema::dropIfExists('policy_assignments');
        Schema::dropIfExists('policy_profiles');
    }
};
