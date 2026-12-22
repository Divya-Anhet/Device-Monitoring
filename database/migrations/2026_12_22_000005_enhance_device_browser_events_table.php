<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_browser_events', function (Blueprint $table) {
            $table->string('source', 32)->default('work_browser')->after('type');
            $table->string('page_title', 255)->nullable()->after('url');
            $table->text('download_url')->nullable()->after('page_title');
            $table->string('mime_type', 127)->nullable()->after('file_extension');
            $table->unsignedBigInteger('file_size')->nullable()->after('mime_type');
            $table->string('download_status', 24)->nullable()->after('file_size');
            $table->index(['device_id', 'type', 'source', 'occurred_at'], 'dbe_device_type_source_idx');
        });
    }

    public function down(): void
    {
        Schema::table('device_browser_events', function (Blueprint $table) {
            $table->dropIndex('dbe_device_type_source_idx');
            $table->dropColumn([
                'source',
                'page_title',
                'download_url',
                'mime_type',
                'file_size',
                'download_status',
            ]);
        });
    }
};
