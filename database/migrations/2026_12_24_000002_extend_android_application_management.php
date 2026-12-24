<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('managed_apps', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->nullable()->constrained('android_management_organizations')->restrictOnDelete();
            $table->unsignedBigInteger('version_code')->nullable();
            $table->string('signer_sha256', 64)->nullable();
            $table->string('apk_path')->nullable();
            $table->unique(['organization_id', 'package_id', 'version_code'], 'dpc_apk_org_package_version_unique');
        });

        Schema::table('device_installed_applications', function (Blueprint $table) {
            $table->string('package_id', 191)->nullable();
            $table->unsignedBigInteger('version_code')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_installed_applications', function (Blueprint $table) {
            $table->dropColumn(['package_id', 'version_code']);
        });
        Schema::table('managed_apps', function (Blueprint $table) {
            $table->dropForeign(['organization_id']);
        });
        Schema::table('managed_apps', function (Blueprint $table) {
            $table->dropUnique('dpc_apk_org_package_version_unique');
        });
        Schema::table('managed_apps', function (Blueprint $table) {
            $table->dropColumn(['organization_id', 'version_code', 'signer_sha256', 'apk_path']);
        });
    }
};

