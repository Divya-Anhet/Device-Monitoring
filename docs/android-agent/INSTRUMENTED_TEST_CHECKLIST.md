# Android Agent Instrumented Test Checklist

Run these checks on a physical Android 8.0–14+ (API 26–34+) device provisioned as **Device Owner**:

1. **Device Owner Provisioning & First-Run Notice**
   - Provision via QR / `adb shell dpm set-device-owner com.company.deviceagent/.AdminReceiver`.
   - Verify first-run notice lists device info, battery/storage/RAM, installed apps, app usage, screen-on time, and opt-in location (only when enabled by policy), and records consent on the server.
2. **Usage Access (`PACKAGE_USAGE_STATS`)**
   - Verify `DeviceOwnerSetup` grants `PACKAGE_USAGE_STATS` automatically under Device Owner.
   - Revoke Usage Access manually in Settings → verify `MainActivity` shows the guided Usage Access prompt linking to `Settings.ACTION_USAGE_ACCESS_SETTINGS` and the dashboard raises a `usage_access_missing` security alert.
3. **Screen-On Time & Unlock Events**
   - Turn screen off, wait 10s, turn screen on, unlock (`ACTION_USER_PRESENT`), wait 30s, turn screen off → verify `"Screen On"` activity duration and `unlock`/`lock` events appear in the dashboard, and the device page labels it `"Screen-on time (Android has no true idle time)"`.
4. **Opt-In Location & Retention**
   - With `location_tracking_enabled = false`, verify no location points are sent.
   - Enable `location_tracking_enabled = true` on a policy profile assigned to the device → verify Device Owner grants `ACCESS_FINE_LOCATION` / `ACCESS_COARSE_LOCATION` and coordinates appear on the device page.
5. **Battery, Storage, RAM Sync**
   - Trigger heartbeat → verify `battery_level`, `battery_status`, `ram_total`/`ram_used`, and `storage_total`/`storage_used` match `adb shell dumpsys battery` / `df`.
6. **targetSdk 34 Managed App Install/Uninstall, Restart, & Wipe**
   - Deploy a signed HTTPS APK from Managed Apps → verify `PackageInstaller` installs silently (`USER_ACTION_NOT_REQUIRED`) and SHA-256 mismatch is rejected.
   - Issue **Uninstall App** for the catalog app → verify uninstall; verify attempting to target `com.company.deviceagent` is blocked.
   - Issue **Restart** → verify `dpm.reboot` reboots the device and reports completion on next boot.
   - Issue **Wipe** (on a disposable test device only!) → verify `Success` is reported to the server before `dpm.wipeDevice(0)` (API 34+) or `dpm.wipeData(0)` executes.
