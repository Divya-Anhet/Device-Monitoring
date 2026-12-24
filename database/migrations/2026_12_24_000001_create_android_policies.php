<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('name', 120);
            $table->timestamps();
        });

        Schema::create('android_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->constrained('android_policies')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('settings');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['policy_id', 'version']);
        });

        Schema::create('android_policy_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('name', 120);
            $table->foreignId('policy_id')->nullable()->constrained('android_policies')->restrictOnDelete();
            $table->unique(['organization_id', 'name']);
        });

        Schema::create('android_policy_devices', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained('android_management_enrollments', 'device_id')->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('android_policy_groups')->restrictOnDelete();
            $table->foreignId('policy_id')->nullable()->constrained('android_policies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('android_policy_devices');
        Schema::dropIfExists('android_policy_groups');
        Schema::dropIfExists('android_policy_versions');
        Schema::dropIfExists('android_policies');
    }
};

