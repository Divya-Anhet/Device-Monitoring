<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_alerts', function (Blueprint $table) {
            $table->boolean('incident_open')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['device_id', 'alert_type', 'incident_open'], 'security_alert_active_incident');
        });

        $outages = ['unexpected_offline', 'prolonged_offline'];
        DB::table('security_alerts')->where(function ($alerts) use ($outages) {
            $alerts->where(function ($other) use ($outages) {
                $other->whereNull('acknowledged_at')->whereNotIn('alert_type', [...$outages, 'agent_uninstalled']);
            })->orWhere(function ($offline) use ($outages) {
                $offline->whereIn('alert_type', $outages)->whereExists(function ($device) {
                    $device->selectRaw('1')->from('devices')->whereColumn('devices.id', 'security_alerts.device_id')
                        ->where('status', 'enrolled')->whereNull('uninstalled_at')
                        ->where(function ($seen) {
                            $seen->whereNull('last_seen_at')->orWhereColumn('last_seen_at', '<=', 'security_alerts.detected_at');
                        });
                });
            })->orWhere(function ($uninstall) {
                $uninstall->where('alert_type', 'agent_uninstalled')->whereExists(function ($device) {
                    $device->selectRaw('1')->from('devices')->whereColumn('devices.id', 'security_alerts.device_id')
                        ->whereNotNull('uninstalled_at');
                });
            });
        })->selectRaw('MAX(id) as id')->groupBy('device_id', 'alert_type')
            ->chunkById(500, function ($alerts) {
                DB::table('security_alerts')->whereIn('id', $alerts->pluck('id'))->update(['incident_open' => true]);
            }, 'id');

        // Preserve all alert rows and their acknowledgments. Older unresolved
        // duplicates and outages with a recorded recovery are closed on upgrade.
        DB::table('security_alerts')->whereNull('incident_open')->whereNull('acknowledged_at')
            ->update(['resolved_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('security_alerts', function (Blueprint $table) {
            $table->dropUnique('security_alert_active_incident');
        });
        Schema::table('security_alerts', function (Blueprint $table) {
            $table->dropColumn(['incident_open', 'resolved_at']);
        });
    }
};
