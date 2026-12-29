<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_policy_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->index(['organization_id', 'id']);
        });

        Schema::create('website_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('name', 120);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('version');
            $table->timestamps();
        });

        Schema::create('website_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->constrained('website_policies')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 120);
            $table->boolean('enabled');
            $table->string('mode', 20);
            $table->json('rules');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['policy_id', 'version']);
        });

        Schema::create('website_managed_devices', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained('devices')->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('android_policy_groups')->restrictOnDelete();
            $table->unsignedBigInteger('reported_revision')->nullable();
            $table->string('status', 20)->nullable();
            $table->string('scope', 40)->nullable();
            $table->string('reason', 80)->nullable();
            $table->timestamp('reported_at')->nullable();
        });

        Schema::create('website_access_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->restrictOnDelete();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->uuid('event_id');
            $table->unsignedBigInteger('revision');
            $table->string('host', 253);
            $table->string('policy_name', 120)->nullable();
            $table->unsignedInteger('policy_version')->nullable();
            $table->string('decision', 8);
            $table->timestamp('observed_at');
            $table->timestamp('received_at');
            $table->unique(['device_id', 'event_id']);
            $table->index(['organization_id', 'id']);
        });

        Schema::create('website_policy_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('kind', 12);
            $table->string('target', 25);
            $table->foreignId('policy_id')->constrained('website_policies')->restrictOnDelete();
            $table->unique(['organization_id', 'kind', 'target']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_policy_assignments');
        Schema::dropIfExists('website_access_events');
        Schema::dropIfExists('website_managed_devices');
        Schema::dropIfExists('website_policy_versions');
        Schema::dropIfExists('website_policies');
        Schema::dropIfExists('website_policy_revisions');
    }
};
