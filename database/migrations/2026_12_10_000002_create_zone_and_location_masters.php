<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->timestamps();
        });

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->timestamps();
            $table->unique(['zone_id', 'name']);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->foreignId('zone_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
        });

        DB::table('devices')->select('id', 'zone', 'location')->whereNotNull('zone')
            ->chunkById(200, function ($devices) {
                foreach ($devices as $device) {
                    if (! filled($device->zone)) {
                        continue;
                    }

                    $zoneId = $this->findOrCreate('zones', ['name' => $device->zone]);
                    $locationId = filled($device->location) ? $this->findOrCreate('locations', [
                        'zone_id' => $zoneId,
                        'name' => $device->location,
                    ]) : null;

                    DB::table('devices')->where('id', $device->id)
                        ->update(['zone_id' => $zoneId, 'location_id' => $locationId]);
                }
            });
    }

    private function findOrCreate(string $table, array $attributes): int
    {
        return DB::table($table)->where($attributes)->value('id')
            ?? DB::table($table)->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('location_id');
            $table->dropConstrainedForeignId('zone_id');
        });

        Schema::dropIfExists('locations');
        Schema::dropIfExists('zones');
    }
};
