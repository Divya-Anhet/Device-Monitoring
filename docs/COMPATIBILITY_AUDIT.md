# Compatibility Audit

> **Status note:** Items verified only via unit/feature mocks without live OS/device execution are marked **untested**.

## 1. Windows 10/11 & Home/Pro
- **[High] MDM RemoteWipe unsupported on Windows Home (`untested`):** `agent-node/commands.js` checks `Win32_OperatingSystem.Caption` and `root\cimv2\mdm\dmmap\MDM_RemoteWipe`. Windows Home editions and non-MDM-enrolled Pro/Enterprise machines lack `MDM_RemoteWipe` and report `unsupported`. Real `doWipeMethod` execution is **untested**.
- **[Medium] Service & Session Helper (`untested`):** `DeviceAgentService.cs` targets .NET Framework 4.x (`v4.0.30319`) and Win32 `WTSQueryUserToken` / `CreateProcessAsUserW` / `WTSDisconnectSession`, which are supported on Windows 10 and 11 (x64). Multi-session Fast User Switching and reboot behavior are **untested** on a live VM.
- **[Low] Bundled `node.exe`:** `build-installer.ps1` bundles the host's `node.exe` (`x64`) into `Program Files\DeviceAgent`, avoiding host PATH dependencies.

## 2. Chrome / Edge Policies
- **[Medium] Registry Policy Scope (`untested`):** `agent-node/policy_manager.js` writes `HKLM\SOFTWARE\Policies\Google\Chrome` and `HKLM\SOFTWARE\Policies\Microsoft\Edge` (`URLBlocklist`, `IncognitoModeAvailability`, `InPrivateModeAvailability`). Requires `LocalSystem` or admin privileges; **untested** in live Chrome/Edge browsers.
- **[Low] Extension Policy ID:** `harden-windows-agent.ps1` uses derived extension ID `kfhcmfhabhkpmoddeoliegffkkpaaomd` matching `chrome-extension/manifest.json` `"key"`.

## 3. Android 10–16 (`minSdk 26`, `targetSdk 34`)
- **[Critical] Android Lint blocked on host JDK 25.0.4:** AGP Lint (`lint` / `lintVitalAnalyzeRelease`) fails with `AndroidLintWorkAction > 25.0.4` because no JDK 21 toolchain is configured in `android-agent/build.gradle.kts` / `settings.gradle.kts`.
- **[High] Debug builds apply `DISALLOW_FACTORY_RESET` and `DISALLOW_SAFE_BOOT` (`untested`):** `DeviceOwnerSetup.kt` applies `DISALLOW_FACTORY_RESET` and `DISALLOW_SAFE_BOOT` even when `BuildConfig.DEBUG` is true, risking bricking/locking out test devices during development if Device Owner cannot be cleared.
- **[High] Debug `usesCleartextTraffic` enabled (`build.gradle.kts`):** `debug` buildType sets `manifestPlaceholders["cleartext"] = "true"` and `network_security_config.xml` sets `cleartextTrafficPermitted="false"` globally (conflicting intent; debug test builds should enforce HTTPS-only with no cleartext).
- **[Medium] `ScreenTimeCollector` BroadcastReceiver on Android 13–16 (`untested`):** `AgentService.kt` calls `ScreenTimeCollector.register(this)` using `registerReceiver(r, filter)` for system broadcasts (`ACTION_SCREEN_ON`, `ACTION_SCREEN_OFF`, `ACTION_USER_PRESENT`), and `onDestroy()` does not call `ScreenTimeCollector.unregister(this)`.
- **[Medium] `PackageInstaller` (`targetSdk 34`) (`untested`):** `AppDeployer.kt` sets `PendingIntent.FLAG_MUTABLE` with explicit `.setPackage(c.packageName)` and `USER_ACTION_NOT_REQUIRED` on API 31+, but does not register a `BroadcastReceiver` for post-commit install/uninstall status callbacks.
- **[Medium] Location & Usage Access (`untested`):** `LocationCollector.kt` relies on `getLastKnownLocation()` (returns `null` if no recent fix exists); `UsageCollector.hasAccess()` + `SysInfo.kt` reports `usage_access_granted` to trigger dashboard alerts.
- **[Low] Wipe API branching (`untested`):** `CommandHandler.kt` uses `dpm.wipeDevice(0)` on API 34+ and `dpm.wipeData(0)` on API < 34. Real wipe is **untested**.
