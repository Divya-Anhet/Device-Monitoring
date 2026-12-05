<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only: nullable columns, Windows rows/agents are unaffected.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            $t->string('fcm_token', 255)->nullable()->after('api_token_hash');   // Phase A4
        });
        Schema::table('device_commands', function (Blueprint $t) {
            $t->json('payload')->nullable()->after('type');                     // Phase A6 (install_app, policy...)
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn('fcm_token'));
        Schema::table('device_commands', fn (Blueprint $t) => $t->dropColumn('payload'));
    }
};
