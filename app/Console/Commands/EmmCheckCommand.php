<?php

namespace App\Console\Commands;

use App\Services\Emm\EmmProvider;
use Illuminate\Console\Command;

class EmmCheckCommand extends Command
{
    protected $signature = 'emm:check';

    protected $description = 'Read-only verification of EMM provider credentials, connectivity, and supported capabilities.';

    public function handle(EmmProvider $provider): int
    {
        $this->info('EMM Provider: ' . $provider->name());
        $this->line('EMM Enabled: ' . (config('emm.enabled') ? 'true' : 'false'));
        $this->line('EMM Wipe Enabled: ' . (config('emm.wipe_enabled') ? 'true' : 'false'));

        if (! $provider->isConfigured()) {
            $this->warn('Provider credentials are not configured in .env (EMM_BASE_URL, EMM_ZOHO_CLIENT_ID, EMM_ZOHO_CLIENT_SECRET, EMM_ZOHO_REFRESH_TOKEN).');
            $this->renderCapabilities($provider->supportedCapabilities());

            return self::FAILURE;
        }

        $result = $provider->checkConnection();
        if (! $result['ok']) {
            $this->error('Connection check failed: ' . $result['message']);
            $this->renderCapabilities($provider->supportedCapabilities());

            return self::FAILURE;
        }

        $this->info($result['message'] . ' (Devices visible: ' . ($result['device_count'] ?? 0) . ')');
        $this->renderCapabilities($provider->supportedCapabilities());

        return self::SUCCESS;
    }

    protected function renderCapabilities(array $capabilities): void
    {
        $rows = [];
        foreach ($capabilities as $feature => $meta) {
            $rows[] = [$feature, $meta['status'], $meta['note']];
        }
        $this->table(['Feature', 'Status', 'Endpoint / Note'], $rows);
    }
}
