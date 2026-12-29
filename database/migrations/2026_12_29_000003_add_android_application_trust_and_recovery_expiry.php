<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_signer_decisions', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->constrained('android_management_organizations')->restrictOnDelete();
            $table->string('fingerprint', 64);
            $table->boolean('approved');
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->primary(['organization_id', 'fingerprint']);
        });
        Schema::table('android_kiosk_recoveries', function (Blueprint $table) {
            $table->timestamp('recovery_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('android_kiosk_recoveries', fn (Blueprint $table) => $table->dropColumn('recovery_expires_at'));
        Schema::dropIfExists('android_signer_decisions');
    }
};
