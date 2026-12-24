<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('managed_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('platform', 20);
            $table->string('package_id', 191);
            $table->string('version', 60);
            $table->string('download_url', 2048);
            $table->string('sha256', 64);
            $table->string('silent_args', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['platform', 'package_id']);
        });

        Schema::table('device_commands', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('sent_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('device_commands', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
        });
        Schema::table('device_commands', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
        Schema::dropIfExists('managed_apps');
    }
};
