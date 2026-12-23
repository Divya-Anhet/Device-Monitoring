<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_management_organizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
        });

        Schema::create('android_management_memberships', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['organization_id', 'user_id']);
        });

        Schema::create('android_management_enrollments', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('state', 24)->default('authorized');
            $table->string('identity_hash', 64)->nullable()->unique();
            $table->string('ticket_hash', 64)->nullable()->unique();
            $table->timestamp('ticket_expires_at')->nullable();
            $table->foreignId('ticket_issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('capabilities')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('android_management_enrollments');
        Schema::dropIfExists('android_management_memberships');
        Schema::dropIfExists('android_management_organizations');
    }
};
