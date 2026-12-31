<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('screen_sessions', function (Blueprint $table) {
            $table->timestamp('first_frame_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('screen_sessions', function (Blueprint $table) {
            $table->dropColumn('first_frame_at');
        });
    }
};
