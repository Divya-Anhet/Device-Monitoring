# Laravel patches (all additive - Windows behaviour unchanged)

I could not see your PHP source, so these are snippets to apply by hand where the inventory said the logic lives.

## 0. Install
- Copy migration + `AndroidProvisioningService.php`, run `php artisan migrate`
- `composer require simplesoftwareio/simple-qrcode` (SVG output needs no GD)
- `.env`: `ANDROID_AGENT_APK_URL=https://<server>/downloads/agent.apk`, `ANDROID_AGENT_SIGNATURE_CHECKSUM=<value>`
  Checksum (URL-safe base64 SHA-256 of signing cert):
  `keytool -exportcert -alias <alias> -keystore <ks> | openssl dgst -binary -sha256 | openssl base64 | tr '+/' '-_' | tr -d '='`

## 1. config/monitoring.php (Windows values = your current ones)
```php
'android' => [
    'package' => 'com.company.deviceagent',
    'apk_url' => env('ANDROID_AGENT_APK_URL'),
    'signature_checksum' => env('ANDROID_AGENT_SIGNATURE_CHECKSUM'),
],
'platform' => [
    'windows' => ['heartbeat_interval' => 10, 'offline_after_seconds' => 60,  'command_timeout_seconds' => 120],
    'android' => ['heartbeat_interval' => 30, 'offline_after_seconds' => 120, 'command_timeout_seconds' => 300],
],
```

## 2. Device::isOnline()
```php
$limit = config("monitoring.platform.{$this->platform}.offline_after_seconds", config('monitoring.offline_after_seconds'));
return $this->status === 'enrolled' && $this->last_seen_at && $this->last_seen_at->isAfter(now()->subSeconds($limit));
```

## 3. DeviceEnrollmentController@heartbeat response
```php
'heartbeat_interval' => config("monitoring.platform.{$device->platform}.heartbeat_interval", config('monitoring.heartbeat_interval')),
// pending_commands: add payload only when present (Windows agent ignores unknown keys)
->map(fn ($c) => ['id' => $c->id, 'type' => $c->type] + ($c->payload ? ['payload' => $c->payload] : []))
```
`DeviceCommand`: add `'payload' => 'array'` to `$casts` and `payload` to `$fillable`.

## 4. Scheduled commands (detect-offline-devices, timeout-commands)
Loop per platform instead of one global threshold:
```php
foreach (['windows', 'android'] as $p) {
    $secs = config("monitoring.platform.$p.offline_after_seconds");
    Device::where('platform', $p)->where('status', 'enrolled')
        ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subSeconds($secs)))
        ->each(/* existing offline logic */);
}
```
Same pattern for command timeouts via `whereHas('device', fn($q) => $q->where('platform', $p))`.

## 5. Device create page (platform = android)
After the flash of the plaintext token:
```blade
@if($device->platform === 'android')
  {!! QrCode::size(280)->generate(app(\App\Services\AndroidProvisioningService::class)->json($plainToken)) !!}
  <p>Scan on the factory-reset device welcome screen (tap 6x) to provision.</p>
@endif
```

## 6. Labels (cosmetic)
- Reports/CSV: "Windows User" -> "Device User"
- `DeviceActivity::formatProcessName()`: append `.exe` only if `$device->platform === 'windows'`
- Command labels: "Lock Workstation" -> "Lock Device"

## 7. Windows regression checklist (run BEFORE merging)
Enroll, heartbeat online/offline (60s), lock, unlock, restart, activities upload, app inventory, screen session consent+frames, reports + CSV.
