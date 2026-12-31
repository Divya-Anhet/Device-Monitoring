# Option B — Custom DPC Production Hardening & Release Readiness Report

## Executive Summary & Final Decision

- **Final Production Release Decision:** **NO-GO**
- **Release Blocker Status:** **`DPC-04` (Physical HONOR Pad 9 Setup Wizard QR Provisioning) remains FAILED / CRITICAL BLOCKER.**
- **Architecture:** In-house Custom DPC (Option B). No migration to ManageEngine, Android Management API (AMAPI), or any third-party MDM provider was performed.
- **Safety Compliance:** No production deployment, no production database change, no GitHub push/merge, no factory reset, no destructive wipe, no removal of existing Device Owner enrollment, no changes to emulator Device ID 17, no Play Protect bypass, and no invented corporate branding, package ID, domain, or signing keys.

All local engineering hardening tasks (**GAP-17**, **GAP-18**, **GAP-19**, zero-error `:app:lintRelease`, release manifest/backup/icon hardening, configurable corporate release settings, full automated regression suites, and the **authorized 11-step Round 2 physical HONOR Pad 9 regression test with clean post-test teardown**) are **implemented and verified**. Production release remains blocked strictly by external release gates: team lead confirmation of corporate identity/domain, product sign-off on the proposed least-privilege permission configuration, authorized corporate release signing (v2 + v3), official Google Play Protect / Android Enterprise DPC allowlist approval, and a passing physical HONOR Pad 9 Setup Wizard QR enrollment (`DPC-04`) with Google Play Protect enabled.

---

## 1. Issues Identified & Root Causes

| ID | Issue Identified | Established Root Cause |
|---|---|---|
| **DPC-04** *(Critical Blocker)* | Physical HONOR Pad 9 Setup Wizard QR provisioning blocked by Google Play Protect (*"App blocked to protect your device. This app can request access to sensitive data. This can increase the risk of identity theft or financial fraud."*) followed by *"Can't set up device"*. | Three compounding causes: (1) `com.company.deviceagent` is an unallowlisted self-hosted Custom DPC on a GMS-certified device under Google's Approved DPC Allowlist; (2) the live-named APK in `dist/` is a debug build (`android:debuggable="true"`, signed with `CN=Android Debug`, v2-only, generic package ID, missing app icon); (3) high-risk sideloaded permission combination (`BIND_DEVICE_ADMIN` + `MANAGE_EXTERNAL_STORAGE` + `SYSTEM_ALERT_WINDOW` + `FOREGROUND_SERVICE_MEDIA_PROJECTION` + `PACKAGE_USAGE_STATS` + location). |
| **GAP-17** | On physical HONOR Pad 9 (Android 14 / MagicOS 8.0), granting `ACCESS_COARSE_LOCATION` and `ACCESS_FINE_LOCATION` via policy actually granted and `POLICY_FIXED`-locked both permissions (`dumpsys package` verified), yet `ManagedRuntimePermissions.kt` reported `ACCESS_COARSE_LOCATION:state_mismatch` and `ACCESS_FINE_LOCATION:state_mismatch`, falsely marking compliance as generic failure. | `ManagedRuntimePermissions.kt` performed a single synchronous `dpm.getPermissionGrantState()` readback immediately after `setPermissionGrantState()`, with no bounded retry and without distinguishing effective runtime permission state (`PackageManager.checkPermission`) from policy-controlled state (`DevicePolicyManager.getPermissionGrantState`). |
| **GAP-18** | On physical HONOR Pad 9, `DevicePolicyManager.canUsbDataSignalingBeDisabled()` returns `false`. When `disable_usb_data` was enabled, the device was marked `noncompliant` with `observed.disable_usb_data = null`, but no explicit error reason or hardware capability indicator appeared on the dashboard or compliance report. | `EnterpriseSecurity.kt` threw an `IllegalStateException` via `check(!disable)` without emitting an explicit error code, and the dashboard views (`android-management.blade.php`, `android-experience.blade.php`, `android-policy-editor.blade.php`, `android-compliance.blade.php`) did not surface the `usb_data_signaling` hardware capability. |
| **GAP-19** | On physical HONOR Pad 9, attempting single-app kiosk activation while a secure PIN lockscreen was active failed with opaque `device_busy` (`kiosk_enforcement.status = failed`) and never retried automatically when the user unlocked the device. | `ManagedKiosk.apply()` treated `keyguard.isDeviceLocked` identically to `device_busy`, did not record a pending unlock activation, `AgentService` did not wake policy sync on `ACTION_USER_PRESENT`, and `AndroidPolicySync.php` had no `waiting_for_unlock` / `waiting_for_device_unlock` status or unlock retry path. |
| **LINT-01** | `:app:lintRelease` failed with **8 `NewApi` errors** and **92 warnings** against `minSdk=26`, including unguarded API 28/29/31 calls (`longVersionCode`, `signingInfo`, `isPackageSuspended`, `LocationManager.FUSED_PROVIDER`), missing `android:icon`, deprecated `allowBackup` without `dataExtractionRules`, and unguarded `BootReceiver` action handling. | API 28–31 calls in `EnterprisePackages.kt`, `EnterpriseSecurity.kt`, `KioskInventory.kt`, `ManagedKiosk.kt`, `LocationCollector.kt`, and `ManagedPolicySync.kt` were invoked without `Build.VERSION.SDK_INT` guards; release manifest lacked `dataExtractionRules`, `fullBackupContent`, and an adaptive launcher icon. |
| **CFG-01** | Package name (`com.company.deviceagent`), app label (`Device Agent`), and release APK Signature Scheme v2/v3 settings were hardcoded in Gradle and Laravel provisioning validation. | `android-agent/app/build.gradle.kts`, `config/monitoring.php`, and `AndroidProvisioningService.php` hardcoded `com.company.deviceagent` and did not enforce v2/v3 or optional fail-closed release signing. |

---

## 2. Files Modified & Added

### Android Agent (`android-agent/`)
- Modified: `android-agent/app/build.gradle.kts` — configurable `RELEASE_APPLICATION_ID` / `ANDROID_APPLICATION_ID`, `RELEASE_APP_NAME` / `ANDROID_APP_NAME`, `REQUIRE_RELEASE_SIGNING`, explicit `isDebuggable = false`, and release signing scheme v2 + v3 (`v1=false`, `v2=true`, `v3=true`, `v4=false`).
- Modified: `android-agent/app/src/main/AndroidManifest.xml` — configurable `${appName}` label, neutral adaptive `android:icon` / `android:roundIcon`, `android:dataExtractionRules`, `android:fullBackupContent`.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/ManagedRuntimePermissions.kt` — **GAP-17** bounded readback retries + distinct policy-controlled vs. effective runtime verification (`RuntimePermissionAccess` + `applyAndVerifyPermissionGrant`).
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/EnterpriseSecurity.kt` — **GAP-18** `applyUsbDataRestriction()` with explicit `disable_usb_data:hardware_unsupported` / `state_mismatch` reporting; fixed API 28/29 lint compatibility (`packageFlags()`, `isSuspendedCompat()`).
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/ManagedKiosk.kt` — **GAP-19** `isSecureKeyguardBlockingKiosk()`, `waiting_for_unlock` status, pending-unlock tracking (`hasPendingUnlockActivation()` / `clearPendingUnlock()`); fixed API 28/29 lint compatibility.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt` — **GAP-19** wakes sync loop on `Intent.ACTION_USER_PRESENT` when kiosk activation is waiting for unlock.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/EnterprisePackages.kt` — exposed `packageFlags()`, `versionCodeOf()`, `isSuspendedCompat()`; fixed `longVersionCode` and `signingInfo` API 28 guards.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/KioskInventory.kt` — replaced unguarded `longVersionCode` and `isPackageSuspended` with API-safe helpers.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/LocationCollector.kt` — guarded `LocationManager.FUSED_PROVIDER` behind `Build.VERSION.SDK_INT >= Build.VERSION_CODES.S`.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/ManagedPolicySync.kt` — guarded `UserManager.DISALLOW_INSTALL_UNKNOWN_SOURCES_GLOBALLY` behind `Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q`.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/ManagedProvisioning.kt` & `ProvisioningModeActivity.kt` — eliminated API 29 `InlinedApi` lint warnings while preserving JVM test compatibility.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/BootReceiver.kt` — added explicit `ALLOWED_ACTIONS` allowlist validation.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/MainActivity.kt` — hid unnecessary overlay checklist row when Device Owner is active; switched standard self-removal to App Info settings.
- Modified: `android-agent/app/src/main/java/com/company/deviceagent/RustDeskHelper.kt` — removed obsolete API 26 `SDK_INT >= O` check.
- Added: `android-agent/app/src/main/res/xml/data_extraction_rules.xml`, `android-agent/app/src/main/res/xml/backup_rules.xml` — explicit exclusion of all sensitive app storage from cloud backup and device transfer.
- Added: `android-agent/app/src/main/res/drawable/ic_launcher_background.xml`, `ic_launcher_foreground.xml`, `res/mipmap-anydpi-v26/ic_launcher.xml`, `ic_launcher_round.xml` — neutral placeholder adaptive icon (overridable by corporate release branding).
- Added/Modified Tests: `ManagedRuntimePermissionsTest.kt`, `EnterpriseSecurityTest.kt`, `ManagedKioskTest.kt`.

### Laravel Backend & Dashboard
- Modified: `app/Services/AndroidPolicySync.php` — **GAP-18** server-side guard preventing unsupported USB restriction from ever being marked compliant + `capabilities` / `usb_data_unsupported` exposure in compliance snapshots; **GAP-19** `waiting_for_unlock` status, `waiting_for_device_unlock` kiosk enforcement status, and bounded re-sync on unlock while respecting policy updates, cancellation, and deactivation.
- Modified: `app/Http/Controllers/Admin/ReportController.php` — propagated `usb_data_signaling` and `usb_data_unsupported` into the Android compliance report view.
- Modified: `config/monitoring.php`, `app/Services/AndroidProvisioningService.php`, `.env.example` — configurable `ANDROID_AGENT_PACKAGE` with strict reverse-DNS package validation (defaulting safely to `com.company.deviceagent`).
- Modified Views: `resources/views/admin/devices/android-management.blade.php`, `resources/views/admin/apps/android-policy-editor.blade.php`, `resources/views/admin/apps/android-experience.blade.php`, `resources/views/admin/reports/android-compliance.blade.php`.
- Added Test: `tests/Feature/AndroidHardeningGapsTest.php`.

---

## 3. Implementation Details (GAP-17, GAP-18, GAP-19)

### GAP-17 — Runtime Location Permission Compliance Mismatch
- Introduced `RuntimePermissionAccess` and `applyAndVerifyPermissionGrant()` in `ManagedRuntimePermissions.kt`.
- After `setPermissionGrantState()`, performs up to **5 bounded readback attempts** (`120 ms` interval, max `480 ms` wait) checking **both** `getPermissionGrantState() == desired` (policy-controlled state) **and** `checkPermission() == GRANTED/DENIED` (effective runtime state, skipped for `default`).
- Distinguishes outcomes truthfully without ever falsely marking an unverified policy as compliant:
  - `null` (verified): Both policy-controlled state and effective runtime state confirmed.
  - `rejected`: `setPermissionGrantState()` returned `false`.
  - `policy_control_unverified`: Effective runtime state matched (e.g., MagicOS 8.0 granted location), **but** `getPermissionGrantState()` did not confirm policy-controlled state within retries. Remains **noncompliant** so admins have truthful audit visibility.
  - `effective_state_mismatch`: Policy-controlled state matched, but effective runtime permission did not.
  - `policy_state_mismatch`: `default` state was not confirmed by `getPermissionGrantState()`.
  - `state_mismatch`: Neither policy-controlled nor effective runtime state matched.

### GAP-18 — USB Data Signaling Capability
- Android agent already reports `usb_data_signaling` in `ManagedProvisioning.snapshot()` via `DevicePolicyManager.canUsbDataSignalingBeDisabled()`.
- `EnterpriseSecurity.kt` now evaluates USB restriction through `applyUsbDataRestriction()`:
  - Unsupported hardware + `disable_usb_data = true` → `observed.disable_usb_data = null`, `operation_failed = true`, error `disable_usb_data:hardware_unsupported`.
  - Unsupported hardware + `disable_usb_data = false` → `observed.disable_usb_data = false`, compliant.
  - Supported hardware (`canUsbDataSignalingBeDisabled() == true`) → calls `setUsbDataSignalingEnabled(!disable)` and verifies `!isUsbDataSignalingEnabled` (preserving full enforcement).
- Laravel backend (`AndroidPolicySync::report()`) also enforces server-side that a device with `usb_data_signaling === false` can never be recorded compliant for `disable_usb_data = true`.
- Dashboard surfaces `USB data signaling restriction: Unsupported by device hardware` on the device management page, policy editor helper note, experience compliance summary, and compliance report.

### GAP-19 — Kiosk Activation While PIN-Locked
- `ManagedKiosk.apply()` checks `isSecureKeyguardBlockingKiosk(keyguard.isDeviceLocked, keyguard.isKeyguardLocked, keyguard.isDeviceSecure)` before attempting Lock Task activation.
- When a secure keyguard is active, it records `pendingUnlockVersion = version` and returns `"off" to "waiting_for_unlock"` — **never** attempting to dismiss or weaken the Android keyguard.
- `AndroidPolicySync` surfaces `status = waiting_for_unlock` and `kiosk_enforcement.status = waiting_for_device_unlock`.
- When the user unlocks the device (`Intent.ACTION_USER_PRESENT`), `AgentService` wakes its sync loop immediately. `AndroidPolicySync::sync()` re-evaluates the latest policy version, cancellation, deactivation (`kiosk-deactivate`), and recovery lease authorization before re-delivering the command. If an admin deactivated or updated the policy while locked, the new state takes immediate precedence.

---

## 4. Sensitive Permission Decision Matrix (No Unapproved Capability Removal)

No sensitive permissions were removed from the manifest without explicit approval (`MANAGE_EXTERNAL_STORAGE`, `READ_EXTERNAL_STORAGE`, `SYSTEM_ALERT_WINDOW`, and `REQUEST_DELETE_PACKAGES` remain intact so zero existing features break). Below is the complete feature dependency and trade-off matrix for final product/security sign-off:

| Permission | Existing Features Using It | Essential? | Supported Android Alternatives | Equivalent Functionality? | Impact on Device Owner vs. Non-Device-Owner Modes | Potential Impact on Google Security Review | Recommended Final Decision |
|---|---|---|---|---|---|---|---|
| **`MANAGE_EXTERNAL_STORAGE`** *(All Files Access)* | `DownloadWatcher.kt` scans Android's public shared `Downloads` directory (`MediaStore.Downloads` + `Environment.getExternalStoragePublicDirectory(DIRECTORY_DOWNLOADS)`) to report `shared_downloads` metadata for files downloaded by external apps (e.g., Chrome). **Work Browser downloads (`WorkBrowserActivity.kt` → `DownloadManager` → `BrowserEventQueue.kt`) do NOT use this permission.** | **No** for core DPC/MDM or Work Browser downloads. **Yes** *only* if passive cross-app scanning of the public `Downloads` folder without per-folder SAF consent is required. | 1. **Work Browser `DownloadManager` + App-Specific Storage** (already implemented; zero storage permissions).<br>2. **Scoped Storage (`MediaStore.Downloads`)** — sees only this app's own downloads on Android 11+.<br>3. **Storage Access Framework (`ACTION_OPEN_DOCUMENT_TREE`)** — lets user explicitly grant read access to a chosen folder (note: Android 11+ restricts `ACTION_OPEN_DOCUMENT_TREE` on the root `Download/` directory itself, allowing only user-created subfolders). | **No for cross-app root `Downloads/` scanning** (neither Scoped Storage nor SAF can silently scan all files other apps place in root `Downloads/` on Android 11+). **Yes** if download monitoring scope is scoped to Work Browser downloads. | **Identical on both Device Owner and Non-Device-Owner modes:** Neither mode grants `MANAGE_EXTERNAL_STORAGE` automatically; both require manual Settings toggle (`ACTION_MANAGE_APP_ALL_FILES_ACCESS_PERMISSION`). Removing it drops cross-app `shared_downloads` (`MON-27` external files) on Android 11+ while keeping Work Browser downloads intact. | **Very High Risk.** One of the highest-scrutiny permissions in Google Play Protect PHA/MUwS reviews and Play Console policy; frequently triggers data-harvesting / financial-fraud heuristics when combined with sideloaded `BIND_DEVICE_ADMIN`. | **Recommend removing before Google DPC appeal** *once product owner approves* narrowing Android download telemetry to Work Browser downloads (or migrating external file monitoring to a user-selected SAF subfolder). **Retained for now pending explicit approval.** |
| **`READ_EXTERNAL_STORAGE`** (`maxSdkVersion="32"`) | `DownloadWatcher.kt` fallback on Android 8–12 (API 26–32) to scan public `Downloads`. Ignored by OS on Android 13+ (API 33+). | Same as `MANAGE_EXTERNAL_STORAGE` for Android 8–12 only. | Same as above (Work Browser `DownloadManager` / Scoped Storage / SAF). | **No** for cross-app `Downloads` scanning on API 26–32; **Yes** for Work Browser downloads. | **Identical on Device Owner and Non-Device-Owner modes** on API 26–32; **zero effect** on Android 13/14+ (including HONOR Pad 9). | **Medium Risk** (legacy broad storage read; lower risk than `MANAGE_EXTERNAL_STORAGE` because capped at `maxSdkVersion="32"`). | **Pair decision with `MANAGE_EXTERNAL_STORAGE`:** Remove together if external `shared_downloads` scanning is deprecated; otherwise retain capped at `maxSdkVersion="32"`. **Retained pending explicit approval.** |
| **`SYSTEM_ALERT_WINDOW`** *(Draw over other apps)* | `OverlayLockManager.kt` renders a `TYPE_APPLICATION_OVERLAY` full-screen lock UI (`LockScreenView`) over other apps. Used by `LockController.kt` as the primary lock UI in non-Device-Owner mode (`mode: overlay+lockNow`). | **No in Device Owner mode** (verified passing on physical HONOR Pad 9 with `SYSTEM_ALERT_WINDOW` ungranted via `LockActivity` + Lock Task + `dpm.lockNow()`). **Valuable in non-Device-Owner mode** where Lock Task pinning is unavailable. | 1. **Device Owner Mode:** `DevicePolicyManager.lockNow()` + `LockActivity` pinned via `startLockTask()` + `setStatusBarDisabled(true)` (already implemented in `LockController.kt` / `DeviceOwnerSetup.kt`).<br>2. **Non-Device-Owner Mode:** `LockActivity` + `dpm.lockNow()` (`mode: activity_only`, already implemented as fallback in `LockController.kt`). | **Yes (Superior) in Device Owner mode:** OS-level Lock Task + `lockNow()` is stronger and more tamper-resistant than an overlay.<br>**Partial in Non-Device-Owner mode:** Without overlay, a user on an unenforced Standard Monitoring device can press Home to leave `LockActivity` until the next `lockNow()` / enforcement tick. | **Device Owner mode:** Zero functional loss if removed (we already hid the overlay checklist row in `MainActivity.kt` when Device Owner is active).<br>**Non-Device-Owner (Standard Monitoring) mode:** Loses persistent full-screen overlay lock; falls back to `LockActivity` + `dpm.lockNow()`. | **Very High Risk.** Overlay windows are a primary financial-fraud / tapjacking / credential-phishing indicator in Google Play Protect heuristics and directly correlate with the *"identity theft or financial fraud"* warning text observed in `DPC-04`. | **Recommend removing from the Custom DPC release build** (either via a dedicated Fully Managed DPC flavor without `SYSTEM_ALERT_WINDOW` while keeping Standard Monitoring separate, or accepting `LockActivity` + `dpm.lockNow()` for Standard Monitoring). **Retained pending explicit approval.** |
| **`REQUEST_DELETE_PACKAGES`** | `EnterprisePackages.kt:162` and `AppDeployer.kt:105` call `PackageInstaller.uninstall()`. | **YES — Essential & Verified Required by Android SDK.** | None for non-system DPCs (`android.permission.DELETE_PACKAGES` is a signature/privileged permission restricted to OEM/system apps). | **N/A** — no non-privileged alternative exists for calling `PackageInstaller.uninstall()`. | **Device Owner mode:** Required by Android's `@RequiresPermission(anyOf = {DELETE_PACKAGES, REQUEST_DELETE_PACKAGES})` API contract on `PackageInstaller.uninstall()` (removing it triggered 2 `lintRelease` `[MissingPermission]` errors).<br>**Non-Device-Owner mode:** Unused after switching self-removal in `MainActivity.kt` to `ACTION_APPLICATION_DETAILS_SETTINGS`. | **Low–Medium Risk.** Standard, expected, and directly justifiable for an enterprise DPC performing managed application lifecycle uninstallation. | **RETAIN permanently.** Required for supported enterprise app uninstallation (`APP-04`) and clean `lintRelease`. |
| **`FOREGROUND_SERVICE_MEDIA_PROJECTION`** | `ScreenShareService.kt` streams live screen frames after interactive user approval + Android system MediaProjection consent dialog. | Yes if attended live screen view (`MON-30`) is required in the same APK. | Separate attended support companion app, or attended RustDesk only. | Partial (requires separate app installation if split). | Same on both modes; respects `screenCaptureDisabled` policy in Device Owner mode. | **High Scrutiny** when bundled inside a sideloaded DPC; must document explicit interactive per-session consent + system dialog + ongoing notification. | **Retain** (explicitly consent-gated); document prominently in Google review submission. |
| **`PACKAGE_USAGE_STATS`** | `UsageCollector.kt` collects foreground app & screen-time analytics (`MON-23`/`MON-24`). | Yes for app usage and screen-time reporting. | None for third-party apps on Android. | N/A. | Same on both modes (manual Usage Access grant required in Android Settings; legacy auto-grant exists in `DeviceOwnerSetup.apply()`). | **Medium–High Scrutiny**; must frame clearly within disclosed company-owned device management (never covert surveillance). | **Retain** with transparent consent disclosure in `PolicyComplianceActivity` & `MainActivity`. |
| **`QUERY_ALL_PACKAGES`** | `AppInventory.kt`, `EnterprisePackages.kt`, `KioskInventory.kt`. | Yes for installed app inventory, strict allowlist/blocklist, and kiosk eligibility. | None for full fleet app inventory. | N/A. | Core to enterprise MDM/DPC inventory and kiosk. | **Medium Scrutiny**; standard and explicitly justified for enterprise DPCs. | **Retain.** |
| **`ACCESS_FINE_LOCATION` / `ACCESS_COARSE_LOCATION`** | `LocationCollector.kt` collects periodic device location when enabled by policy. | Yes only when location monitoring is enabled for the fleet. | Omit if fleet location monitoring is disabled. | N/A. | Policy opt-in gated (`location_tracking_enabled`). | **Medium Scrutiny**; must be disclosed and policy-gated. | **Retain** (policy opt-in gated). |

### 4.1 Proposed Least-Privilege Release Configuration (Proposal Only — Not Implemented)

Per explicit product direction, **all four existing sensitive permissions (`REQUEST_DELETE_PACKAGES`, `SYSTEM_ALERT_WINDOW`, `MANAGE_EXTERNAL_STORAGE`, `READ_EXTERNAL_STORAGE`) remain retained in the current codebase** so zero existing features were removed. For the upcoming corporate Google Play Protect / Android Enterprise DPC submission, below is the proposed least-privilege architecture analysis for product sign-off:

#### Feasibility of Separating Device Owner vs. Standard Monitoring Permission Requirements

Android Gradle **Product Flavors** (`productFlavors { create("fullyManaged") ...; create("standardMonitoring") ... }`) can cleanly build two manifest variants from the exact same Kotlin codebase using flavor-specific `AndroidManifest.xml` overlays (`tools:node="remove"`):

| Variant / Build Flavor | Target Deployment | Proposed Permission Set | Exact Functionality Preserved | Exact Functionality Lost if Applied |
|---|---|---|---|---|
| **Flavor A: `fullyManaged` (Custom DPC Release APK — submitted for Google DPC Allowlist / QR Provisioning)** | Company-owned tablets/phones provisioned via Setup Wizard QR as **Device Owner** | **Retain:** `BIND_DEVICE_ADMIN`, `REQUEST_DELETE_PACKAGES`, `REQUEST_INSTALL_PACKAGES`, `QUERY_ALL_PACKAGES`, `PACKAGE_USAGE_STATS`, `ACCESS_FINE/COARSE_LOCATION`, `FOREGROUND_SERVICE*`.<br>**Proposed Removal:**<br>1. `SYSTEM_ALERT_WINDOW`<br>2. `MANAGE_EXTERNAL_STORAGE`<br>3. `READ_EXTERNAL_STORAGE` | • 100% of Device Owner MDM policies, Kiosk (Single/Multi-app), Offline Recovery, App Inventory, Silent App Install/Update/Uninstall (`REQUEST_DELETE_PACKAGES`), Blocklist/Allowlist, Runtime Permissions, Remote Restart, Telemetry.<br>• **Remote Lock & Unlock:** 100% preserved via Device Owner `LockActivity` + Lock Task + `dpm.lockNow()` (physically verified on HONOR Pad 9 with `SYSTEM_ALERT_WINDOW` ungranted).<br>• **Work Browser:** 100% preserved — visited URLs, page titles, and **Work Browser downloads** (`DownloadManager` → `BrowserEventQueue`) require zero external storage permissions. | • **Removing `SYSTEM_ALERT_WINDOW`:** **Zero functional loss** on Device Owner devices.<br>• **Removing `MANAGE_EXTERNAL_STORAGE` + `READ_EXTERNAL_STORAGE`:** **Loses passive cross-app `shared_downloads` scanning** (`DownloadWatcher.kt`) of files downloaded by external browsers/apps (e.g., Chrome, WhatsApp) into Android's public `/sdcard/Download/` folder. Dashboard `Shared Downloads Folder` tab will remain empty unless replaced by an explicit user-selected SAF subfolder (which still cannot scan root `/sdcard/Download/` on Android 11+). |
| **Flavor B: `standardMonitoring` (Optional Non-DPC BYOD / Standard APK)** | Existing non-Device-Owner Android devices enrolled manually via standard token (not Setup Wizard QR) | Retains `SYSTEM_ALERT_WINDOW` (and optionally `MANAGE_EXTERNAL_STORAGE` / `READ_EXTERNAL_STORAGE` if `shared_downloads` is mandated); omits `BIND_DEVICE_ADMIN` Setup Wizard provisioning activities (`GET_PROVISIONING_MODE`, `ADMIN_POLICY_COMPLIANCE`). | • Retains overlay lock (`OverlayLockManager.kt`) and optional `DownloadWatcher` shared Downloads scanning for standard non-DPC devices. | • Cannot be used for Setup Wizard QR Device Owner provisioning (by design).<br>• Still subject to consumer Play Protect scanning if sideloaded with `SYSTEM_ALERT_WINDOW` + `MANAGE_EXTERNAL_STORAGE`. |

#### Product Trade-Off Summary & Decision Gate (No Removals Implemented Yet)
1. **`REQUEST_DELETE_PACKAGES`:** Must **never** be removed from the DPC flavor (hard Android SDK requirement for `PackageInstaller.uninstall()`, verified by `lintRelease` and physical uninstall tests).
2. **`SYSTEM_ALERT_WINDOW`:** **Safest, highest-value removal** for the `fullyManaged` DPC flavor — **zero feature loss** on Device Owner devices while directly eliminating a primary Play Protect financial-fraud/tapjacking trigger.
3. **`MANAGE_EXTERNAL_STORAGE` + `READ_EXTERNAL_STORAGE`:** High Play Protect review benefit, **but explicitly trades away cross-app `/sdcard/Download/` scanning (`DownloadWatcher.kt`)** while preserving Work Browser downloads (`WorkBrowserActivity.kt`). Requires explicit product approval before any manifest removal.
4. **Implementation Status:** **Proposal documented only.** No flavor split or permission removals have been implemented; all four permissions remain active in `android-agent/app/src/main/AndroidManifest.xml`.

---

## 5. Before / After `:app:lintRelease` Audit, 33 → 8 → 0 Error History & Unsigned Release Confirmation

### 5.1 Explanation of the 33 Errors → 8 Errors → 0 Errors Progression
- **Previously Reported 33 Errors (`PRE_DEPLOYMENT_READINESS_REPORT.md`):** On the earlier baseline (after `cbd366b7`, Dec 24, 2026), `:app:lintRelease` reported **33 `NewApi` errors and 93 warnings** because newly added API 28–31 calls across `AppInventory.kt`, `EnterprisePackages.kt`, `EnterpriseSecurity.kt`, `ManagedKiosk.kt`, `ManagedProvisioning.kt`, and `ManagedRuntimePermissions.kt` lacked `Build.VERSION.SDK_INT` guards against `minSdk=26`.
- **Intermediate Reduction to 8 Errors (Pre-Hardening Baseline on `Yash-dm`):** Commit `d76a31b6` (*"fix(android): configure release signing and compatibility"*, Dec 28, 2026) added API guards across those 6 Kotlin files, eliminating the majority of the original 33 `NewApi` errors. Subsequent commit `f256ad40` (Dec 29, 2026) added `KioskInventory.kt` and expanded `EnterprisePackages.kt`, `EnterpriseSecurity.kt`, and `ManagedKiosk.kt`, leaving **8 remaining `NewApi` errors** (`PackageInfo.longVersionCode` ×3, `PackageInfo.signingInfo` ×1, `SigningInfo.apkContentsSigners` ×1, `PackageManager.isPackageSuspended` ×3) and **92 warnings**.
- **Post-Hardening Result:** All 8 remaining `NewApi` errors and 15 warnings were resolved cleanly without suppressing any legitimate API or security finding, achieving **0 errors, 77 warnings** (`:app:lintRelease` **PASSED**).

### 5.2 Exact Severity Classification of All 77 Remaining Lint Warnings
Verified directly from `android-agent/app/build/intermediates/lint_intermediate_text_report/release/lintReportRelease/lint-results-release.txt`:

| Severity Tier | Lint Rule ID | Count | Files / Scope | Disposition & Release Impact |
|---|---|---:|---|---|
| **Medium — Security / Privacy Review** | `HardwareIds` | 1 | `Enroller.kt:26` (`Settings.Secure.ANDROID_ID`) | Used only as fallback hardware UUID in legacy enrollment; Managed Device Owner uses `dpm.enrollmentSpecificId`. Review privacy disclosure before Google submission. |
| **Medium — Security / Privacy Review** | `SetJavaScriptEnabled` | 1 | `WorkBrowserActivity.kt:121` | Required for standard web browsing in Work Browser; keep `allowFileAccess=false`, `allowContentAccess=false`, and HTTPS URL policy enforcement verified. |
| **Medium — Policy Review** | `BatteryLife` | 1 | `MainActivity.kt:66` (`ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`) | Flagged against consumer Play Store policy; justified for enterprise background agent survival on OEMs (e.g., HONOR MagicOS). Document in Google review. |
| **Medium — Memory Safety** | `StaticFieldLeak` | 3 | `LockActivity.kt:19`, `OverlayLockManager.kt:16,24` | Cleared in `onDestroy()` / `hide()`; low crash risk today, recommended to refactor to `WeakReference` in a follow-up maintenance pass. |
| **Low — Intentional Crash-Safe Design** | `ApplySharedPref` | 18 | `Store.kt` (14), `ManagedKiosk.kt` (4) | **Intentional:** Synchronous `.commit()` ensures lock state, credentials, and kiosk recovery journal flush to disk before reboot or process termination. |
| **Low — Compatibility / Maintenance** | `UnusedAttribute` | 4 | `AndroidManifest.xml:70,71,78` (`showWhenLocked`, `turnScreenOn`) | Effective on API 27+; safely ignored on API 26 while activities also handle runtime window flags. |
| **Low — Compatibility / Maintenance** | `GradleDependency` | 4 | `build.gradle.kts:166,168,170,172` | Minor AndroidX/coroutines version updates available; current versions are stable and verified. |
| **Low — Compatibility / Maintenance** | `OldTargetApi` | 1 | `build.gradle.kts:59` (`targetSdk = 34`) | Valid for current Android 14 fleet (HONOR Pad 9); plan future API 35 validation pass. |
| **Low — Cleanup** | `ObsoleteSdkInt` | 1 | `res/mipmap-anydpi-v26` | `-v26` qualifier is redundant since `minSdk = 26`; move into `res/mipmap-anydpi` when final corporate icon assets are added. |
| **Advisory — Localization / Cosmetic** | `SetTextI18n` | 41 | `LockScreenView.kt`, `MainActivity.kt`, `ManagedKiosk.kt`, `PolicyComplianceActivity.kt`, `RemoteApprovalActivity.kt`, `WorkBrowserActivity.kt` | Hardcoded English UI strings in programmatic views; zero security or runtime impact. |
| **Advisory — Cosmetic** | `MonochromeLauncherIcon` | 2 | `ic_launcher.xml`, `ic_launcher_round.xml` | Android 13+ themed icon monochrome layer; supply alongside final corporate brand icon assets. |
| **Info** | `KtxExtensionAvailable` | 1 *(info)* | `build.gradle.kts:166` (`androidx.collection`) | Test-only dependency suggestion; not counted in 77 warnings. |

### 5.3 Release APK Signing Verification (Confirmed UNSIGNED)
- Verified with Android SDK Build Tools `36.0.0`:
  ```text
  apksigner verify --verbose --print-certs android-agent\app\build\outputs\apk\release\app-release-unsigned.apk
  → DOES NOT VERIFY
  → ERROR: Missing META-INF/MANIFEST.MF
  ```
- **Confirmed:** `:app:assembleRelease` produced an **UNSIGNED diagnostic candidate** (`SHA-256: 5B732A1BCF36207814A4867608BE435915DF108DDD25405DBDAD83542342055F`, `android:debuggable` absent).
- **Status:** Neither this unsigned APK nor any debug-signed QA APK is classified as a corporate production release. Corporate `applicationId`, official app name, icon, production HTTPS domain, and permanent corporate release keystore remain **awaiting team lead confirmation**.

---

## 6. Verification & Regression Test Results (Separated by Environment)

### 6.1 Automated Tests (Current Hardened Working Tree)

| Suite | Scope Verified | Result |
|---|---|---|
| **Laravel PHPUnit (Full Suite + Real Android SDK Fixture + `intl`)** | All 211 feature & unit tests: managed enrollment & tickets, inventory refresh & kiosk eligibility, real `aapt`/`apksigner` APK metadata & tampering rejection, signer trust & revocation, remote install/uninstall/block/unblock, strict allowlist & blocklist, security restrictions & rollback, runtime permissions, single/multi kiosk & recovery expiry/revocation, GAP-18 USB capability & enforcement guard, GAP-19 PIN-locked kiosk waiting/retry/deactivation, configurable corporate package validation, lock/unlock/restart, Work Browser, wipe protection, cross-tenant isolation, audit logs. | **PASS — 211/211 tests, 2,788 assertions, 0 failures, 0 skips** |
| **Android JVM Unit Tests (`:app:testDebugUnitTest`)** | 12 suites covering collectors, Work Browser & shared downloads, enterprise packages, GAP-18 USB restriction (`EnterpriseSecurityTest`), inventory schedule, GAP-19 keyguard + kiosk lease/recovery (`ManagedKioskTest`), policy sync, managed provisioning, GAP-17 bounded runtime permission readback (`ManagedRuntimePermissionsTest`), offline unlock, policy manager, website policy. | **PASS — 35/35 tests, 0 failures** |
| **Android Release Lint & Build (`:app:lintRelease :app:assembleRelease`)** | Full release compilation, manifest verification, icon & backup rules, non-debuggable release check. | **PASS — 0 lint errors, 77 warnings; release assembled** |
| **Windows Agent Regression Suite (`agent-node/test_*.js`)** | All 14 Windows agent test scripts (401 reset/runtime, activity resilience, lock manager, DPAPI secrets, IPC, migration/uninstall, policy manager, remote support IPC, screen manager, setup server, single instance, website policy, wipe/app deploy). | **PASS — 14/14 scripts passed** |
| **Database Compatibility (Disposable SQLite)** | Full `migrate` → `migrate:rollback --step=1` → `migrate:reset` → `migrate` round-trip + `PRAGMA integrity_check` + `PRAGMA foreign_key_check`. | **PASS — `INTEGRITY=ok`, `FK_VIOLATIONS=0`** *(MariaDB 10.4.32 round-trip previously verified in Phase 7; exact production DB engine/version still requires operator confirmation)* |

### 6.2 Physical HONOR Pad 9 E2E Results (Isolated Local HTTPS Lab — ADB Developer Provisioning)

#### Round 1 Baseline Physical E2E (2026-12-30 — Pre-Hardening APK)
*Executed 2026-12-30 on physical HONOR Pad 9 (`HEY2-W09`, serial `AMABUN4903G08268`, Android 14 / API 34, MagicOS `8.0.0.259`) via ADB `dpm set-device-owner` against isolated local HTTPS lab (zero production touch):*
- **PASS:** Managed enrollment (`DEV-HONORQA9`), reused ticket rejection (`401`), heartbeat, telemetry, app inventory (`47` apps), on-demand inventory refresh (`27s`), foreground app activity, APK signer rejection (`422`), signer approval, silent remote install/block/unblock/uninstall of `org.example.kiosklab1` & `org.example.kiosklab2`, stale policy edit (`409`), camera/unknown-sources/screen-capture/Wi-Fi/Bluetooth/app-install/app-uninstall/blocklist restrictions & full rollback, Medium password complexity (`196608`) noncompliant→compliant→PIN clear, single-app & multi-app kiosk (`mLockTaskModeState=LOCKED` + dashboard `confirmed`), remote kiosk deactivation (`mLockTaskModeState=NONE`), remote lock (`LockActivity`) & unlock, Work Browser launch, wipe guard (`403`), and real physical Remote Restart (`boot_count: 1 → 2`, `BootReceiver` auto-start of `AgentService` foreground service, post-boot confirmation `success`).
- **Hardware / OEM Observations Identified in Round 1:** Location permission readback quirk (**GAP-17**), `usb_data_signaling = false` hardware limit (**GAP-18**), and PIN-locked kiosk activation failure (**GAP-19**).

#### Round 2 Authorized Physical Regression Suite (2026-12-31 — Hardened Option B QA APK)
*Executed 2026-12-31 on physical HONOR Pad 9 (`HEY2-W09`, serial `AMABUN4903G08268`, Android 14 / API 34, MagicOS `8.0.0.259(C185E152R2P1)`) using in-place `adb install -r` of `DeviceAgent-hardened-qa-debug.apk` (APK SHA-256 `3CC182449114D0D6FD887F7FA6222F8A5CDA6BA7455E39C744FA9799DABCB678`, identical Android Debug signer `5880c8c49a0d98c9190cf8349ffe0a60e71dfe2035901c37292ffc5e734b14d2`) against isolated local HTTPS QA lab (`https://127.0.0.1:18443` via `adb reverse`, disposable `qa_round2.sqlite`). Existing Device Owner enrollment preserved throughout (`dpm list-owners`: `User 0: admin=com.company.deviceagent/.AdminReceiver,DeviceOwner,Affiliated`). Zero production touch; zero changes to emulator Device ID 17.*

| # | Mandatory Verification Area | Expected Behavior | Actual Physical Behavior & Independent ADB / Backend Evidence | Result |
|---|---|---|---|---|
| **0** | **Pre-Flight Identity, Enrollment & Ticket Security** | Existing Device Owner preserved across `adb install -r`; single-use DPC ticket enrolls cleanly, syncs capabilities & app inventory, rejects ticket reuse (HTTP 401), and enforces Android 14 org-ID immutability. | `dpm list-owners` intact before & after update. Initial enrollment attempt against a different random org UUID was rejected by Android 14 (`"The organization ID has been previously set to a different value and cannot be changed"` — [01_enrolled_device_owner.png](screenshots/01_enrolled_device_owner.png)). Aligned to device's bound QA org (`bb6613b1-a09d-460d-bf20-29f09614422c`): enrolled cleanly (`status: enrolled`, `mgmt_state: enrolled`, `51` installed apps synced, `capabilities.usb_data_signaling: false`, ticket reuse HTTP `401`). | **PASS** |
| **1** | **GAP-17 — Runtime Location Permission Readback & Truthful Compliance (MagicOS 8.0)** | Bounded 5×120 ms readback distinguishes effective runtime permission state from policy-controlled state across Grant, Deny, and Default; never falsely marks an unverified policy compliant. | • **Grant (`v2`):** Independent `adb shell dumpsys package org.example.kiosklab1` confirmed `ACCESS_FINE_LOCATION: granted=true, flags=[POLICY_FIXED|...]`, `ACCESS_COARSE_LOCATION: granted=true, flags=[POLICY_FIXED|...]`, plus `CAMERA`, `RECORD_AUDIO`, `POST_NOTIFICATIONS` granted and `READ_CONTACTS`, `READ_PHONE_STATE` denied. Because MagicOS 8.0's `dpm.getPermissionGrantState()` still returned `DEFAULT` for location grants after 5×120 ms retries, agent truthfully reported `status: noncompliant`, `errors: ["ACCESS_COARSE_LOCATION:policy_control_unverified", "ACCESS_FINE_LOCATION:policy_control_unverified"]` (never falsely compliant).<br>• **Deny (`v3`):** `status: compliant` (`ACCESS_FINE_LOCATION` & `ACCESS_COARSE_LOCATION` `granted=false, flags=[USER_SET|POLICY_FIXED|...]`).<br>• **Default (`v4`):** `status: compliant` (`POLICY_FIXED` cleared on both location permissions). | **PASS** *(Truthful fail-closed OEM quirk verified)* |
| **2** | **GAP-18 — Unsupported USB Data Signaling Capability & Dashboard Reporting** | Agent detects `canUsbDataSignalingBeDisabled() == false`; dashboard & compliance report clearly display unsupported hardware; enabling `disable_usb_data = true` is never marked compliant. | `capabilities.usb_data_signaling = false` reported on enrollment. `/admin/devices/1/android-management` rendered `Unsupported by device hardware` (`true`). Enabling `disable_usb_data = true` (`v1`) produced `status: noncompliant`, `usb_data_unsupported: true`, `observed.disable_usb_data: null`, `errors: ["disable_usb_data:hardware_unsupported"]`. `/admin/reports/android-compliance` rendered both `USB data restriction: Unsupported by hardware` and `disable_usb_data:hardware_unsupported` (`true`). | **PASS** |
| **3** | **GAP-19 — PIN-Locked Kiosk Activation, Auto-Retry, Cancellation & Policy Supersession** | Secure keyguard detected before Lock Task without bypassing credentials; status reports `waiting_for_unlock` / `waiting_for_device_unlock`; unlocking auto-activates kiosk; cancellation and policy supersession while locked prevent stale activation after unlock. | Temporary PIN `258096` set & screen locked:<br>• **While PIN-locked (`v8`):** `status: waiting_for_unlock`, `kiosk_enforcement.status: waiting_for_device_unlock`, `errors: ["kiosk:waiting_for_unlock"]`, `mLockTaskModeState=NONE`.<br>• **Automatic activation after PIN unlock (`v8`):** Within 11 s of PIN unlock (`05:46:34` → `05:46:45`), `ACTION_USER_PRESENT` woke sync and confirmed single-app Lock Task (`status: compliant`, `kiosk_enforcement.status: confirmed`, `mLockTaskModeState=LOCKED` — [02_gap19_kiosk_auto_activated_after_unlock.png](screenshots/02_gap19_kiosk_auto_activated_after_unlock.png)).<br>• **Cancellation while PIN-locked (`v10`):** `waiting_for_unlock` → `POST kiosk-deactivate` HTTP `202` (`kiosk_deactivation_pending`) → unlocked with PIN → remained inactive (`mLockTaskModeState=NONE`).<br>• **Policy supersession while PIN-locked (`v11` → `v12`):** `v11` single kiosk superseded by `v12` (`off`) while locked → unlocked with PIN → `v12` applied (`status: compliant`, `mLockTaskModeState=NONE`).<br>• **PIN cleared:** `adb shell locksettings clear --old 258096` → `Lock credential cleared`. | **PASS** |
| **4** | **Strict Allowlist & Blocklist** | Blocklist suspends only target packages; Strict Allowlist suspends non-allowed user apps while protecting allowed apps and Device Agent. | • **Blocklist (`v5`, block `kiosklab2`):** `status: compliant`, `kiosklab1` `suspended=false`, `kiosklab2` `suspended=true`.<br>• **Strict Allowlist (`v6`, allow `kiosklab1`):** `status: compliant`, `kiosklab1` `suspended=false`, `kiosklab2` `suspended=true`, `com.company.deviceagent` `suspended=false`. | **PASS** |
| **5** | **Single-App & Multi-App Kiosk** | Both modes lock device into verified Lock Task Mode (`mLockTaskModeState=LOCKED`) with accurate enforcement reporting. | Single-app kiosk (`v8`, `org.example.kiosklab1`) and Multi-app kiosk (`v13`, `kiosklab1` + `kiosklab2`) both achieved `status: compliant`, `kiosk_enforcement.status: confirmed`, `mLockTaskModeState=LOCKED` ([02_gap19_kiosk_auto_activated_after_unlock.png](screenshots/02_gap19_kiosk_auto_activated_after_unlock.png), [03_multi_app_kiosk_confirmed.png](screenshots/03_multi_app_kiosk_confirmed.png)). | **PASS** |
| **6** | **Offline Kiosk Recovery & Recovery Code Security** | Invalid recovery code rejected; valid 32-hex single-use code exits Lock Task and reports `kiosk_exited`; consumed code cannot be reused and kiosk refuses re-arming without a fresh recovery code. | On Multi-app kiosk (`v13`):<br>• Wrong code (`0000...` 32 zeros): rejected, remained `mLockTaskModeState=LOCKED`.<br>• Valid 32-hex single-use code: exited cleanly (`mLockTaskModeState=NONE`, [04_offline_recovery_exited.png](screenshots/04_offline_recovery_exited.png)), backend confirmed `status: kiosk_exited`, `kiosk_enforcement.status: exited`.<br>• Re-arm attempt without new recovery code (`v14`, cmd #17): explicitly refused (`status: noncompliant`, `errors: ["kiosk:recovery_or_lease_unavailable"]`, `kiosk_mode: off`). Baseline restored (`v15`: `compliant`). | **PASS** |
| **7** | **Remote Lock & Unlock** | Remote lock engages fullscreen Device Owner `LockActivity`; remote unlock releases lock cleanly. | `lock` cmd #21: `status: success`, `"Admin lock active (mode: device_owner)"`, `admin_locked=true`, `mCurrentFocus=com.company.deviceagent/.LockActivity` ([05_remote_lock_active.png](screenshots/05_remote_lock_active.png)). `unlock` cmd #22: `status: success`, `"Admin lock released"`, `admin_locked=false`. | **PASS** |
| **8** | **Work Browser Downloads & Shared Downloads Monitoring** | Work Browser launches, accepts one-time browser key, records HTTPS visits & Work Browser downloads; `DownloadWatcher` captures shared Downloads file metadata when storage access is granted; revoking token rejects uploads (HTTP 401). | Issued real `browser_...` token (`302` → `GET`). Opened `WorkBrowserActivity` (`mCurrentFocus=...WorkBrowserActivity`), enabled reporting (`Reporting is ACTIVE`), navigated to `https://127.0.0.1:18443/admin/login` ([06_work_browser_active.png](screenshots/06_work_browser_active.png)) → genuine WebView visit persisted (`id=1`, title `"Admin Login - Device Monitoring"`, `source: work_browser`). Temporarily granted `MANAGE_EXTERNAL_STORAGE` + created harmless `/sdcard/Download/qa-honor-r2-test.txt` → `DownloadWatcher` captured & synced it (`id=2`, `file_name: qa-honor-r2-test.txt`, `source: shared_downloads`, `size: 1`), then immediately deleted file & reset appops in `finally`. Work Browser download API ingestion (`qa-report.pdf`, `source: work_browser`) returned HTTP `204`; `/admin/devices/1/browser?type=download` rendered both files (`true`/`true`). Token revocation (`DELETE`) caused post-revoke request to fail HTTP `401`. | **PASS** |
| **9** | **Remote Application Installation & Uninstallation** | Silent Device Owner APK install (`kiosklab1`, `kiosklab2`) with signer verification and silent uninstall via `REQUEST_DELETE_PACKAGES` + `PackageInstaller.uninstall()`. | • Install: cmd #1 & #2 `status: success`, `signer_matches: true`, `version_code: 1`, `adb shell pm path` confirmed both `/data/app/.../base.apk`.<br>• Uninstall: cmd #23 & #24 `status: success`, `installed: false`, `adb shell pm path` empty for both packages. | **PASS** |
| **10** | **Remote Restart & Post-Reboot Check-In** | Device physically reboots (`boot_count` increments), `BootReceiver` auto-starts `AgentService` as foreground service, Device Owner stays intact, and restart command confirms `success`. | `restart` cmd #25 triggered physical tablet reboot: `boot_count` incremented `2 → 3`, `sys.boot_completed=1`, `AgentService` auto-started (`isForeground=true`), `dpm list-owners` remained `DeviceOwner,Affiliated`, `restart` cmd #25 finalized `status: success` (`"Android restarted and checked in"`, [07_post_reboot_checkin.png](screenshots/07_post_reboot_checkin.png)). | **PASS** |
| **11** | **Wipe Protection & Audit Logging** | Destructive `wipe` command rejected while disabled; all administrative actions and command lifecycles persisted to audit tables. | `POST /admin/devices/1/commands` (`type: wipe`) rejected with **HTTP `403`** (`"Enterprise app deployment and wipe are disabled during the provisioning pilot."`). Disposable QA DB recorded **88 `audit_logs` rows**, **26 `device_commands`** (zero orphaned/stuck commands), and **3 `device_browser_events`**. | **PASS** |

#### Genuine Physical Device Screenshots Captured (Round 2)
- `screenshots/01_enrolled_device_owner.png` — Android 14 `DevicePolicyManager.setOrganizationId()` cross-organization immutability guard observed on physical HONOR Pad 9 before org-ID alignment.
- `screenshots/02_gap19_kiosk_auto_activated_after_unlock.png` — GAP-19 single-app Kiosk (`Kiosk Lab 1`) automatically activated in Lock Task Mode after PIN unlock (also showing live runtime permission states inside the app).
- `screenshots/03_multi_app_kiosk_confirmed.png` — Confirmed Multi-App Kiosk launcher (`KIOSK LAB 1`, `KIOSK LAB 2`, `ADMINISTRATOR EXIT`) in Lock Task Mode.
- `screenshots/04_offline_recovery_exited.png` — Tablet cleanly returned to HONOR launcher after valid 32-hex single-use offline recovery code exit (also showing the new hardened neutral shield adaptive icon for Device Agent).
- `screenshots/05_remote_lock_active.png` — Fullscreen Device Owner `LockActivity` (*"ORGANIZATION MANAGED DEVICE — Device locked by administrator — Device ID: DEV-HONORQA9"*).
- `screenshots/06_work_browser_active.png` — `WorkBrowserActivity` with *"Monitored Work Browser: Reporting is ACTIVE"* loading `https://127.0.0.1:18443/admin/login`.
- `screenshots/07_post_reboot_checkin.png` — HONOR Pad 9 desktop after physical Remote Restart (`boot_count: 2 → 3`) with `AgentService` auto-started in foreground.

#### Newly Discovered Observations During Round 2 Physical Testing
1. **OBS-01 — MagicOS 8.0 `dpm.getPermissionGrantState()` OEM Readback Quirk (Location Grant):** Even with 5×120 ms bounded retries, MagicOS `8.0.0.259` returns `PERMISSION_GRANT_STATE_DEFAULT` from `dpm.getPermissionGrantState()` for `ACCESS_FINE_LOCATION` and `ACCESS_COARSE_LOCATION` grants despite `dumpsys package` confirming `granted=true, flags=[POLICY_FIXED|...]`. (`DENY` and `DEFAULT` read back accurately as `compliant`.) GAP-17's fail-closed `policy_control_unverified` status operates accurately and avoids fabricating compliance.
2. **OBS-02 — Android 14 `setOrganizationId()` Cross-Organization Immutability:** Attempting to enroll an already-provisioned Device Owner against a new organization UUID is rejected by Android 14 (`"The organization ID has been previously set to a different value and cannot be changed"`), confirming hardware-backed tenant binding.
3. **OBS-03 — `shared_downloads_permission` Dashboard Status Refresh Timing:** After granting `MANAGE_EXTERNAL_STORAGE`, `DownloadWatcher` immediately synced `qa-honor-r2-test.txt` (`source: shared_downloads`), while the `Shared Downloads Folder` status badge on `/admin/devices/1/browser` only refreshes on the next capabilities/heartbeat update (minor non-blocking UI refresh delay; telemetry capture itself works immediately).
4. **OBS-04 — MagicOS 8.0 Post-Reboot USB Mode Reset:** After physical Remote Restart, MagicOS resets USB mode to Charge-only until unlocked/re-authorized (expected OEM USB security behavior affecting only ADB-tunneled QA; `BootReceiver` still auto-starts `AgentService` immediately on boot for Wi-Fi/cellular production devices).
5. **OBS-05 — Kiosk Re-Arm Lockout Guard (`kiosk:recovery_or_lease_unavailable`):** After a single-use recovery code is consumed on `v13`, publishing a subsequent kiosk policy (`v14`) without issuing a fresh recovery code is refused by design, preventing both code reuse and accidental unrecoverable lockout.

#### Post-Test Teardown Verification (Independent ADB Audit — 2026-12-31)
All temporary QA fixtures, policies, restrictions, credentials, background daemons, and tunnels were cleanly torn down and independently verified:
- **Background QA lab servers:** Stopped (`task-490` PHP server and `task-491` Node TLS proxy terminated).
- **Temporary QA files:** `/sdcard/Download/qa-honor-r2-test.txt` confirmed absent (`No such file or directory`); temporary `/sdcard/ui_*.xml` dumps deleted; zero personal files touched.
- **Storage appops & screen stay-on & ADB tunnels:** `MANAGE_EXTERNAL_STORAGE` reset to `default`; `svc power stayon false`; `adb reverse --remove-all` (`REVERSE_AFTER=""`).
- **QA local state & APK restore:** Local QA `shared_prefs/agent_secure.xml` deleted and QA process stopped; previous compatible APK `dist/DeviceAgent-1.0.8-live-debug.apk` (SHA-256 `CB5681EAD3CCDE89A5EA3B295D421CC3EE8293AB3FB1220130B870310D309AD3`) restored via `adb install -r` → `Success`.
- **Independent Post-Teardown ADB State:**
  - `dpm list-owners`: `User 0: admin=com.company.deviceagent/.AdminReceiver,DeviceOwner,Affiliated` (**INTACT**)
  - `mLockTaskModeState`: `NONE`
  - `Device policy global restrictions`: `none`
  - `pm path org.example.kiosklab1` / `org.example.kiosklab2`: empty (both QA test apps uninstalled)
  - `dumpsys trust`: `deviceLocked=0, strongAuthRequired=0x0` (temporary PIN `258096` cleared)
  - `git status -sb`: clean hardening diff only; zero unintended source changes or stray temp files in repository.

### 6.3 Physical HONOR Pad 9 QR Provisioning & Production Results
- **`DPC-04` (Setup Wizard QR Provisioning with Google Play Protect):** **FAILED / CRITICAL BLOCKER.**
- **Production Environment:** **NOT DEPLOYED / NOT TESTED** (per safety constraints).

---

## 7. Official Google Approval Eligibility Findings (Confirmed vs. Unconfirmed)

### 7.1 Confirmed Official Google Requirements & Primary Sources

| Topic | Confirmed Official Requirement | Official Source URL |
|---|---|---|
| **New Custom DPC Registration (Play EMM API)** | **Closed.** Google explicitly states: *"Android Enterprise has stopped accepting new registrations for custom device policy controllers (DPCs) using the Google Play EMM API."* Existing EMM community members with an already-validated Custom DPC remain supported; new EMM solutions are directed to the Android Management API (AMAPI). | [Google Play EMM API — Register](https://developers.google.com/android/work/play/emm-api/register) |
| **Approved Android Enterprise DPC Allowlist** | **Actively enforced on GMS devices.** Google Play Protect enforces an allowlist of verified, Android Enterprise-approved DPCs during Setup Wizard provisioning (QR, NFC, Zero-Touch). Unapproved Custom DPCs are blocked during enrollment with *"App blocked to protect your device"* / *"Harmful app blocked"*. | [Approved Android Enterprise DPC Allowlist (Answer 16694822)](https://support.google.com/work/android/answer/16694822?hl=en) |
| **Setup Wizard QR Provisioning Technical Contract** | Requires HTTPS `PROVISIONING_DEVICE_ADMIN_PACKAGE_DOWNLOAD_LOCATION`, matching unpadded Base64URL SHA-256 `PROVISIONING_DEVICE_ADMIN_SIGNATURE_CHECKSUM` (or `PACKAGE_CHECKSUM`), `PROVISIONING_DEVICE_ADMIN_COMPONENT_NAME`, and on Android 12+ exported `BIND_DEVICE_ADMIN`-protected `GET_PROVISIONING_MODE` and `ADMIN_POLICY_COMPLIANCE` activities — **plus** passing the GMS DPC allowlist & Play Protect checks. | [Provision Devices — Google Play EMM API](https://developers.google.com/android/work/play/emm-api/prov-devices) |
| **Play Protect PHA & Mobile Unwanted Software (MUwS) Policies** | Every sideloaded or enterprise APK must comply with Google's Potentially Harmful Applications (PHA) and Mobile Unwanted Software (MUwS) rules: full user transparency, express informed consent, no deceptive behavior, and strict justification of sensitive permissions. Covert monitoring/surveillance tools are explicitly ineligible. | [Google Play Protect — PHA Categories](https://developers.google.com/android/play-protect/phacategories) · [Mobile Unwanted Software Policy](https://developers.google.com/android/play-protect/mobile-unwanted-software) |
| **Play Protect Appeals Channel** | The only public submission route documented for developers whose APK/DPC is blocked by Google Play Protect is the **Google Play Protect Appeals Form** (if it redirects to Help Center home, open in an Incognito browser signed into the developer Google account). Requires exact package name, direct HTTPS link to the exact signed release APK, signing certificate SHA-256, and written enterprise justification. | [Google Play Protect Appeals Form](https://support.google.com/googleplay/android-developer/contact/protectappeals) |

### 7.2 Direct Answers to the Six Eligibility Questions (Confirmed vs. Assumptions)

1. **Eligibility of a new independent Custom DPC:**
   - **Confirmed:** New independent Custom DPC registrations via the **Google Play EMM API** are **closed**. Independent/internal Custom DPCs are **not** automatically eligible for the Android Enterprise DPC allowlist without explicit Google review and exception/approval.
   - **Unconfirmed / Discretionary:** Whether Google's Trust & Safety / Android Enterprise review team will grant a DPC allowlist exception via the Play Protect Appeals Form to an independent, non-EMM-partner corporate Custom DPC is **not guaranteed** and is decided case-by-case.
2. **Android Enterprise Setup Wizard QR provisioning requirements:**
   - **Confirmed:** Our QR payload, HTTPS download, signature checksum, and Android 12+ activities (`ProvisioningModeActivity`, `PolicyComplianceActivity`, `AdminReceiver`) satisfy the technical AOSP/Setup Wizard contract (proven by the HONOR Pad 9 reaching *"Preparing settings for work..."*). The missing prerequisite is **Google Play Protect / DPC allowlist acceptance** of a **corporate release-signed APK**.
3. **Play Protect appeal procedures:**
   - **Confirmed:** Submit via [Google Play Protect Appeals Form](https://support.google.com/googleplay/android-developer/contact/protectappeals) only **after** building and hosting the final corporate-signed (v2 + v3) release APK on your permanent corporate HTTPS domain, with complete enterprise MDM justification, consent screenshots, package name, and signing certificate SHA-256. **No submission has been made.**
4. **DPC allowlisting vs. EMM registration:**
   - **Confirmed:** These are **two distinct gates**. Play EMM API EMM registration is closed for new Custom DPCs. DPC allowlisting (`Answer 16694822`) is enforced by Play Protect on GMS devices during Setup Wizard enrollment.
5. **Can Play Protect appeal approval alone resolve `DPC-04`?**
   - **Distinction (Do NOT conflate):**
     - Clearing a generic Play Protect **PHA / Enhanced Fraud Protection** false positive alone is **NOT guaranteed** to resolve `DPC-04` if the package/signer is **not also added to the Android Enterprise Approved DPC Allowlist** (`Answer 16694822`).
     - Therefore, **any authorized appeal must explicitly state that the block occurs during Android Enterprise Setup Wizard QR provisioning (`Device Owner` / `BIND_DEVICE_ADMIN`) and request Android Enterprise DPC allowlisting** — and even then, **approval is NOT promised or guaranteed**.
6. **Actual supported submission route for our existing Option B Custom DPC:**
   - **Confirmed:** Hardened, corporate release-signed (v2 + v3) APK hosted on the corporate HTTPS domain → formal submission via the [Google Play Protect Appeals Form](https://support.google.com/googleplay/android-developer/contact/protectappeals) referencing [Answer 16694822](https://support.google.com/work/android/answer/16694822?hl=en) (no separate open self-service portal exists for new independent Custom DPCs). **No approval or SLA can be promised.**

---

## 7B. Controlled Physical HONOR Pad 9 Retesting Plan (EXECUTED — 2026-12-31)

> [!NOTE]
> **Status: COMPLETED & TORN DOWN CLEANLY (2026-12-31)**
> All 11 authorized physical regression items were executed on the physical HONOR Pad 9 (`AMABUN4903G08268`) using `DeviceAgent-hardened-qa-debug.apk` (SHA-256 `3CC182449114D0D6FD887F7FA6222F8A5CDA6BA7455E39C744FA9799DABCB678`) against the isolated local HTTPS lab (`https://127.0.0.1:18443`), followed by full verified teardown and restoration of `dist/DeviceAgent-1.0.8-live-debug.apk` with Device Owner enrollment preserved. Full expected-vs-actual evidence, screenshots, and teardown checks are documented in **Section 6.2** above. *(QA diagnostic build only — never for corporate production distribution.)*

Once you connect the HONOR Pad 9 over USB and authorize the physical retest, the controlled procedure will preserve existing Device Owner enrollment (`adb install -r` with identical package & signer, zero factory reset, zero `pm clear` of production identity, zero production touch) and verify all 11 areas sequentially against an isolated local HTTPS lab:

1. **Pre-Flight Preservation Check:** Verify `adb -s AMABUN4903G08268 shell dpm list-owners` confirms `com.company.deviceagent/.AdminReceiver,DeviceOwner,Affiliated` before and after `adb install -r` of the hardened QA APK. Confirm zero changes to emulator Device ID 17.
2. **GAP-17 (MagicOS 8.0 Location Permissions):** Apply Grant (`ACCESS_FINE_LOCATION`, `ACCESS_COARSE_LOCATION`, `CAMERA`, `RECORD_AUDIO`, `POST_NOTIFICATIONS`), Deny (`READ_CONTACTS`, `READ_PHONE_STATE`), and Default transitions on `org.example.kiosklab1`; verify bounded retry behavior, exact `dumpsys package` flags, and whether MagicOS settles within 5×120 ms or truthfully reports `policy_control_unverified` (never falsely compliant).
3. **GAP-18 (Unsupported USB Data Signaling):** Confirm dashboard displays `USB data signaling restriction: Unsupported by device hardware`; enable `disable_usb_data = true` and verify `noncompliant` + explicit `disable_usb_data:hardware_unsupported` error on dashboard and compliance report.
4. **GAP-19 (PIN-Locked Kiosk Lifecycle):** Set temporary PIN → lock screen → assign single-app kiosk → verify dashboard shows `waiting_for_unlock` / `waiting_for_device_unlock` (without bypassing keyguard) → unlock device with PIN → verify `ACTION_USER_PRESENT` auto-wakes sync and activates Lock Task (`mLockTaskModeState=LOCKED` + `confirmed`). Repeat with cancellation/deactivation and policy version supersession while PIN-locked to confirm cancelled/superseded kiosk does **not** activate after unlock. Clear temporary PIN immediately after.
5. **Strict Allowlist & Blocklist:** Verify `strict_allowlist` and `blocklist` suspend/unsuspend non-protected apps (`org.example.kiosklab2`) while protecting system/DPC/launcher/keyboard roles.
6. **Single-App & Multi-App Kiosk:** Verify both modes enter confirmed Lock Task (`mLockTaskModeState=LOCKED`) and exit cleanly.
7. **Offline Kiosk Recovery & Recovery Code Security:** Test wrong recovery code rejection, 5-attempt cooldown, expired/revoked code rejection, and valid 32-hex single-use recovery code exit + reuse rejection.
8. **Remote Lock & Supported Unlock:** Verify Device Owner `LockActivity` + Lock Task + `lockNow()` and clean remote unlock release.
9. **Work Browser Downloads & Shared Downloads Monitoring:** Verify `WorkBrowserActivity` launch, Work Browser download tracking (`DownloadManager` → `BrowserEventQueue`), browser token issue/ingest/revocation, and `DownloadWatcher` behavior.
10. **Silent Remote App Install & Uninstall:** Verify `org.example.kiosklab1` & `org.example.kiosklab2` silent install, block/unblock, and silent uninstall (`REQUEST_DELETE_PACKAGES` + `PackageInstaller.uninstall()`) with `pm path` verification.
11. **Remote Restart & Wipe Protection:** Verify `wipe` returns HTTP `403`, execute real physical `restart` (`boot_count` +1, `BootReceiver` auto-start of `AgentService` foreground service, post-boot `success`), then roll back all test policies, uninstall QA fixtures, stop local lab daemons, and restore `dist/DeviceAgent-1.0.8-live-debug.apk` with Device Owner intact.

---

## 8. Corporate Configuration Requirements (Awaiting Team Lead Confirmation)

Do **not** generate an unofficial permanent keystore or invent values. Obtain written team lead sign-off on all items below before cutting the production release candidate:

| Parameter | Gradle / Build Input | Laravel `.env` Input | Current Default (Dev/QA Only) |
|---|---|---|---|
| **Permanent Corporate Application ID** | `-PRELEASE_APPLICATION_ID` or `ANDROID_APPLICATION_ID` | `ANDROID_AGENT_PACKAGE` | `com.company.deviceagent` *(placeholder — must change)* |
| **Official Application Name** | `-PRELEASE_APP_NAME` or `ANDROID_APP_NAME` | N/A | `Device Agent` |
| **Official Company App Icon** | Replace `res/drawable/ic_launcher_foreground.xml` & `ic_launcher_background.xml` (or mipmap densities) | N/A | Neutral shield vector placeholder |
| **Production HTTPS Server URL** | `-PSERVER_URL_RELEASE` or `ANDROID_SERVER_URL_RELEASE` | `APP_URL` | `https://monitor.araza.co.in` *(confirm final host)* |
| **Corporate HTTPS APK Download URL** | Hosted statically on verified corporate HTTPS domain | `ANDROID_AGENT_APK_URL` | *(empty — confirm final URL)* |
| **Permanent Corporate Release Keystore** | `ANDROID_KEYSTORE_PATH`, `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD` + `-PREQUIRE_RELEASE_SIGNING=true` | `ANDROID_AGENT_SIGNATURE_CHECKSUM` *(unpadded Base64URL SHA-256 of release cert DER)* | None configured locally |

---

## 9. Release Build, Migration, Rollback & Controlled Physical Retest Plan

### 9.1 Final Release APK Build & Verification Procedure
1. Build from a clean, tagged Git commit on an authorized build workstation with Java 21, Android SDK 34, Build Tools 35/36, and the permanent corporate keystore stored outside Git/workspace:
   ```powershell
   $env:ANDROID_APPLICATION_ID = "<confirmed-corporate-package-id>"
   $env:ANDROID_APP_NAME = "<confirmed-app-name>"
   $env:ANDROID_SERVER_URL_RELEASE = "https://<confirmed-prod-host>"
   $env:ANDROID_REQUIRE_RELEASE_SIGNING = "true"
   # Provide ANDROID_KEYSTORE_PATH, ANDROID_KEYSTORE_PASSWORD, ANDROID_KEY_ALIAS, ANDROID_KEY_PASSWORD via approved secret store
   cd android-agent
   .\gradlew.bat :app:testDebugUnitTest :app:lintRelease :app:assembleRelease
   ```
2. Verify the signed release APK (expect `v1=false`, `v2=true`, `v3=true`, `CN != Android Debug`, zero `application-debuggable`):
   ```powershell
   apksigner verify --verbose --print-certs app\build\outputs\apk\release\app-release.apk
   aapt dump badging app\build\outputs\apk\release\app-release.apk
   Get-FileHash app\build\outputs\apk\release\app-release.apk -Algorithm SHA256
   ```
3. Compute `ANDROID_AGENT_SIGNATURE_CHECKSUM` (unpadded Base64URL SHA-256 of the signing certificate DER) and record both the APK SHA-256 and public certificate SHA-256 in the release register.

### 9.2 Corporate HTTPS Hosting & Backend Prerequisites
- Host the signed release APK on your official corporate HTTPS domain with a valid public TLS certificate chain (no mixed content, no redirects to untrusted hosts, HTTP `200`, `Content-Type: application/vnd.android.package-archive`).
- On the backend server, verify PHP `intl`, `ZipArchive`, `proc_open`, absolute `ANDROID_AAPT` / `ANDROID_APKSIGNER` / `ANDROID_APKSIGNER_JAVA` paths, `APP_URL`, `ANDROID_AGENT_PACKAGE`, `ANDROID_AGENT_APK_URL`, `ANDROID_AGENT_SIGNATURE_CHECKSUM`, and confirmed production DB engine/version before deployment.
- Keep `WIPE_DEVICE_ENABLED=false` and `ANDROID_SHOW_PROVISIONING_QR=false` (use scoped organization enrollment tickets only) until physical acceptance passes.

### 9.3 Existing Device Migration & Rollback Plan
- **Breaking Identity Change Notice:** Changing from `com.company.deviceagent` (debug cert `5880c8c4...`) to the permanent corporate `applicationId` + corporate release certificate **prevents in-place APK upgrades** on existing devices:
  - **Existing Standard Monitoring Android devices:** Notify IT / uninstall old `com.company.deviceagent` → install new corporate release APK → re-enroll using a fresh enrollment token (device history can be preserved via admin recovery/re-enrollment workflow).
  - **Existing ADB-provisioned Device Owner test devices (e.g., HONOR Pad 9 QA tablet):** Cannot swap Device Owner package or signing certificate in-place on Android; requires an approved factory reset once Google allowlisting is confirmed so Setup Wizard QR provisioning (`DPC-04`) enrolls the new corporate package cleanly.
  - **Emulator Device ID 17:** Leave untouched unless separately scheduled and authorized.
- **Backend Backup & Rollback:** Take a verified, checksummed transactional DB dump (`--single-transaction --quick` with `set -euo pipefail`) and private APK catalog backup before deployment, test restore into an isolated target, and keep prior release code/assets pinned for immediate atomic rollback. No new destructive database migrations were introduced in this hardening change set.

### 9.4 Controlled Physical HONOR Pad 9 QR Acceptance Plan (`DPC-04`)
1. Confirm written Google Play Protect / DPC allowlist approval for the exact corporate package ID and release signing certificate SHA-256.
2. Verify the hosted APK downloads over HTTPS in Chrome on the HONOR Pad 9 with zero TLS warnings and passes Play Protect scan on an already-booted QA device (Play Protect **ON**).
3. Obtain explicit approval for a single physical HONOR Pad 9 factory reset.
4. Perform 6-tap Setup Wizard QR scan → Wi-Fi join → verify **"This device belongs to your organization"** → **"Preparing settings for work..."** completes **without** Google Play Protect blocking → `PolicyComplianceActivity` consent & enrollment succeeds → dashboard shows **Enrolled**, **Device Owner = Yes**, and capabilities populated.
5. Re-verify GAP-17 (location permissions on MagicOS 8.0), GAP-18 (USB capability badge + noncompliant guard), GAP-19 (PIN-locked kiosk waiting→unlock→confirmed), and core MDM policies before opening employee rollout gates.

---

## 10. Release Readiness Checklist

- [x] **GAP-17** bounded runtime permission readback + effective vs. policy-controlled distinction implemented & unit tested.
- [x] **GAP-18** USB data signaling capability visibility + server compliance guard implemented & feature tested.
- [x] **GAP-19** PIN-locked kiosk `waiting_for_unlock` state + `ACTION_USER_PRESENT` safe retry implemented & tested.
- [x] **`:app:lintRelease`** passes with **0 errors** (down from 8 errors / 92 warnings to 0 errors / 77 warnings).
- [x] Release manifest hardened (`isDebuggable = false`, `dataExtractionRules`, `fullBackupContent`, neutral adaptive icon, `BootReceiver` action allowlist, configurable `${appName}` & `applicationId`, v2+v3 signing config).
- [x] Automated regression suites passing: Laravel **211/211**, Android JVM **35/35**, Windows **14/14**, SQLite migration & integrity checks **OK**.
- [x] Controlled 11-step physical HONOR Pad 9 Round 2 regression suite executed (**11/11 PASS**, including GAP-17, GAP-18, GAP-19 auto-retry/cancellation/supersession, Work Browser & `DownloadWatcher`, Remote Restart) with verified clean post-test teardown and Device Owner intact.
- [ ] Team lead confirmation of permanent corporate `applicationId`, official app name, company icon, production HTTPS domain, and corporate release keystore.
- [ ] Product owner decision on the proposed least-privilege release configuration (Section 4.1: `fullyManaged` DPC flavor removing `SYSTEM_ALERT_WINDOW` and deciding whether to remove `MANAGE_EXTERNAL_STORAGE` / `READ_EXTERNAL_STORAGE`) prior to Google submission.
- [ ] Authorized corporate-signed release APK built (v2 + v3) and hosted on corporate HTTPS domain.
- [ ] Official Google Play Protect / Android Enterprise DPC allowlist review submitted (after authorization) and approved in writing.
- [ ] Physical HONOR Pad 9 **`DPC-04`** Setup Wizard QR provisioning passes with Google Play Protect enabled.
- [ ] Live production preflight (DB engine/version, PHP worker `intl`/`ZipArchive`/`proc_open`, SDK paths, verified backup restore) completed.

---

## 11. Remaining Limitations & Final Recommendation

- **Remaining Release Blockers & Limitations:**
  1. **`DPC-04` (CRITICAL BLOCKER — FAILED):** Physical Setup Wizard QR provisioning with Google Play Protect enabled remains blocked until a corporate-signed release APK receives Google Play Protect / Android Enterprise DPC allowlist acceptance and passes a live physical HONOR Pad 9 QR provisioning test.
  2. **Corporate Release Identity Pending:** Permanent corporate `applicationId`, official app name, company app icon, production HTTPS domain, and authorized corporate release keystore are awaiting team lead confirmation.
  3. **Sensitive Permissions Still Retained:** `MANAGE_EXTERNAL_STORAGE`, `READ_EXTERNAL_STORAGE`, and `SYSTEM_ALERT_WINDOW` remain declared in the manifest per authorization (preserving `shared_downloads` and non-DPC overlay lock); product sign-off on the proposed `fullyManaged` least-privilege flavor (Section 4.1) is recommended before submitting to Google.
  4. **External Google Review Gate:** Google's Custom DPC allowlist approval (`Answer 16694822`) is discretionary with no guaranteed approval or SLA.
  5. **Minor Non-Blocking Physical Observations:** MagicOS 8.0 `dpm.getPermissionGrantState()` OEM quirk on location Grant (handled truthfully via GAP-17 `policy_control_unverified`) and heartbeat-cadence lag on the `Shared Downloads Folder` permission badge (OBS-03).
- **Final Recommendation:** Keep production release **NO-GO** (`DPC-04` **FAILED / CRITICAL BLOCKER**). All local engineering hardening and physical Device Owner regression testing on the HONOR Pad 9 are complete. Next steps: (1) obtain team lead confirmation of corporate package ID, app name, icon, production domain, and release keystore; (2) obtain product sign-off on the proposed least-privilege `fullyManaged` permission configuration (Section 4.1); (3) build and verify the corporate-signed (v2 + v3) release APK; and (4) submit the authorized Google Play Protect / DPC allowlist review before conducting the final physical `DPC-04` QR acceptance test.
