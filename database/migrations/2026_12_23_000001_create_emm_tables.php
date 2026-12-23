<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emm_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->nullable()->unique()->constrained('devices')->nullOnDelete();
            $table->string('provider', 32)->default('manageengine');
            $table->string('external_device_id', 120);
            $table->string('device_name')->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->string('os_version', 64)->nullable();
            $table->string('enrollment_mode', 32)->default('fully_managed');
            $table->string('status', 32)->default('pending');
            $table->timestamp('last_synced_at')->nullable();
            $table->json('raw_metadata')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'external_device_id']);
        });

        Schema::create('emm_policies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('provider', 32)->default('manageengine');
            $table->string('external_profile_id', 120)->nullable();
            $table->unsignedInteger('current_version')->default(1);
            $table->boolean('is_published')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('emm_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('emm_policy_id')->constrained('emm_policies')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('settings');
            $table->json('unsupported_features')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['emm_policy_id', 'version']);
        });

        Schema::create('emm_policy_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('emm_policy_id')->constrained('emm_policies')->cascadeOnDelete();
            $table->foreignId('emm_policy_version_id')->constrained('emm_policy_versions')->cascadeOnDelete();
            $table->string('target_type', 16)->default('device'); // device | group
            $table->foreignId('emm_device_id')->nullable()->constrained('emm_devices')->cascadeOnDelete();
            $table->string('external_group_id', 120)->nullable();
            $table->string('group_name', 150)->nullable();
            $table->string('compliance_status', 24)->default('pending'); // pending | applied | failed | unsupported
            $table->text('error_reason')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['emm_device_id', 'compliance_status']);
        });

        Schema::create('emm_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('emm_device_id')->constrained('emm_devices')->cascadeOnDelete();
            $table->string('command_type', 48);
            $table->json('payload')->nullable();
            $table->string('status', 24)->default('pending'); // pending | sent | applied | failed | unsupported
            $table->text('error_reason')->nullable();
            $table->string('external_command_id', 120)->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->index(['emm_device_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emm_commands');
        Schema::dropIfExists('emm_policy_assignments');
        Schema::dropIfExists('emm_policy_versions');
        Schema::dropIfExists('emm_policies');
        Schema::dropIfExists('emm_devices');
    }
};
