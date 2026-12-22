# Pre-Test Fixes

Prioritized findings from `COMPATIBILITY_AUDIT.md` and `SAFETY_RISKS.md` to fix before building test artifacts:

## Critical
1. **Configure JDK 21 Gradle Toolchain for Android Lint:**
   - Add Java 21 toolchain / `foojay-resolver-convention` (or JDK 21 `JAVA_HOME`) so `./gradlew lint` and `./gradlew lintVitalAnalyzeRelease` pass cleanly without `25.0.4` UAST crashes.
2. **Prevent Test Device Lockout in Android Debug Builds:**
   - Do **not** apply `DISALLOW_FACTORY_RESET`, `DISALLOW_SAFE_BOOT`, or `DISALLOW_DEBUGGING_FEATURES` when `BuildConfig.DEBUG` is true.
   - Add a **debug-only** action (in `src/debug/` so it never exists in release builds) to remove Device Owner (`DevicePolicyManager.clearDeviceOwnerApp`).
3. **Add Windows Recovery Documentation & Standalone Script:**
   - Create `docs/WINDOWS_RECOVERY.md` and a standalone PowerShell recovery script (`agent-node/installer/recover-windows-device.ps1`) to remove `DeviceMonitoringAgent` service, `DeviceMonitoringAgentWatchdog` task, and Chrome/Edge policies from an admin account or Safe Mode.

## High
4. **Standardize DPAPI Filename to `secrets.dpapi`:**
   - Rename `device_secret.dpapi` to `secrets.dpapi` consistently across `secret_store.js`, `agent.js`, `DeviceAgentService.cs`, `DeviceAgent.iss`, `build-installer.ps1`, `migrate-legacy-agent.ps1`, `make-package.ps1`, docs, and unit tests.
5. **Enforce HTTPS-Only (Cleartext Off) in Android Debug Test Builds:**
   - Set `manifestPlaceholders["cleartext"] = "false"` in `android-agent/app/build.gradle.kts` `debug` buildType (matching `network_security_config.xml`) so test builds never allow cleartext HTTP or TLS bypasses.
6. **Document Windows Wipe Behavior Clearly:**
   - Keep `ALLOW_WINDOWS_WIPE=false` by default (reports `"unsupported"`). Explicitly document in `docs/SAFETY_RISKS.md` / `docs/WINDOWS_RECOVERY.md` that when enabled on MDM-enrolled Pro/Enterprise, `MDM_RemoteWipe` performs a real OS reset (not just agent cleanup).
7. **Support `/SERVERURL=` Override in `DeviceAgent.iss`:**
   - Allow `DeviceAgent-Setup-*.exe /SERVERURL=https://...` silent/CLI parameter override in `DeviceAgent.iss` (and default test build to `https://deicemonitoring.duckdns.org`).

## Medium / Low (Deferred / Documented)
- Register/unregister `ScreenTimeCollector` cleanly in `AgentService.onDestroy()`.
- Add `PackageInstaller` async status `BroadcastReceiver` for post-commit Android APK install/uninstall feedback.
- Live VM / physical device testing for Windows service, Fast User Switching, Chrome/Edge blocking, Android Device Owner, and `PackageInstaller`.
