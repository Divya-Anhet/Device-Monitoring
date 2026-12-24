# Phase 4 Android application management and security policies

## Baseline and setup

Phase 2 and Phase 3 were present before edits. The pre-change Laravel run passed 159 tests. The Android unit task and Windows setup, activity, lock, screen view and remote-support IPC regressions passed. Phase 3 was still local workspace work. Phase 4 builds on it without a commit or merge.

1. Use isolated Laravel SQLite and the trusted HTTPS lab from Phase 3. Run `php -d extension=intl artisan migrate` against that database. Enable `ANDROID_MANAGEMENT_ENABLED`, `ANDROID_POLICY_MANAGEMENT_ENABLED` and `ANDROID_ENTERPRISE_APPS_ENABLED` in the lab process. Phase 4 defaults to disabled.
2. Set `ANDROID_AAPT` to the Android SDK `aapt` executable. On Windows set `ANDROID_APKSIGNER` to `build-tools/<version>/lib/apksigner.jar` with Java on PATH. A native SDK executable can also be used. Configure `ANDROID_APK_SIGNERS_JSON` as a JSON map of organization UUIDs to approved lower-case SHA-256 certificate fingerprints. Obtain the fingerprints from the signing operator. The private keys remain with their operators.
3. Open **Devices → enrolled Android test device → Android management enrollment → Enterprise Android apps and security**. Upload a standalone APK with the declared package, numerical version code and independently verified SHA-256 digest. The private APK cap is 100 MiB. Set PHP and reverse proxy upload limits to match your pilot requirements.
4. Choose the device or Phase 3 group and queue an operation. Compare the APK deployment history and existing installed-app inventory after the device reports. Group actions target current group members with a limit of 200 devices for a single action.
5. Publish a security policy in the same workspace or through the Phase 3 API. Assign it through the existing device/group policy APIs. Verify **View compliance** and use the existing version rollback or unassign workflow if needed. Wait for restored-state readback before disabling the Phase 4 flag. Turning a feature flag off cannot remove a restriction from an offline device.

## Application and command flow

The organization-scoped catalog reuses `managed_apps` and the agent’s installed inventory adds package ID and version code. It checks file SHA-256, the APK package and version, and exactly one current signer approved for the organization using Android SDK tools. The APK stays on the private Laravel filesystem. Downloads are authorized for the assigned device, its dispatched command and its time window. The Android agent fetches only from the configured HTTPS origin, refuses redirects, limits bytes, and verifies the file digest, package, version and approved signing certificate before invoking PackageInstaller.

A device can queue an app command offline for 24 hours. Duplicate active requests reuse the command ID. A conflicting active action is denied. The server dispatches only one at a time per device. Unanswered dispatches time out after three minutes during device polling or catalog history access, and are not automatically reissued. A timeout cannot undo an operation Android already committed. The operator can inspect inventory before retrying.

Install and uninstall use PackageInstaller asynchronously with a non-exported status receiver. The result is verified against PackageManager before Laravel records success. Android can reject the operation or return that interaction is required. The agent does not launch a prompt on the user’s behalf or bypass it. Android 12 and later are supported for this Fully Managed command path. [Android PackageInstaller](https://developer.android.com/reference/android/content/pm/PackageInstaller) [Install session user-action setting](https://developer.android.com/reference/android/content/pm/PackageInstaller.SessionParams#setRequireUserAction(int))

The agent protects its package, the existing remote-support package, platform namespaces, installed system apps, active device admins, current home app, current input method and managed always-on VPN. It rejects a nonmatching installed signer and refuses downgrades. The app lists apply to packages in the approved company catalog. The allowlist rejects DPC installs outside the list and suspends catalog apps omitted from it. The blocklist suspends selected catalog apps. Neither targets arbitrary device apps. Use the native installation restriction for broader user installation controls. [Android package suspension](https://developer.android.com/reference/android/app/admin/DevicePolicyManager#setPackagesSuspended(android.content.ComponentName,java.lang.String%5B%5D,boolean))

## APIs and database

| Path | Purpose |
|---|---|
| `GET /admin/android-apps/{organization}` | Organization-scoped catalog and deployment history. Web session and Super Admin membership required. |
| `POST /admin/android-apps/{organization}` | Multipart `name`, `package_id`, `version_code`, `sha256` and `apk`. JSON returns HTTP 201 after validation. |
| `POST /admin/android-apps/{organization}/{app}/commands` | `target_type` of device or group, numeric `target_id`, and `action` of install, uninstall, block or unblock. JSON returns HTTP 202 and command IDs. |
| `POST /api/v1/devices/android-apps/sync` | HTTPS bearer returns next command or null, with package, version code, signer and SHA-256. |
| `GET /api/v1/devices/android-apps/{command}/download` | HTTPS bearer download limited to the device and dispatched unexpired install. |
| `POST /api/v1/devices/android-apps/{command}/result` | HTTPS bearer submits reason, installed state, observed version, signer match and suspension state. |
| Existing Android policy routes | Versioned security flags, password complexity, application list mode and approved package IDs. Protocol 2 opts into the expanded snapshot. |

`2026_12_24_000002_extend_android_application_management.php` adds nullable organization, signature, private path and version code fields to `managed_apps` and nullable package and version code fields to `device_installed_applications`. Existing rows retain their legacy behavior. Policy and app execution reuse `device_commands`, and catalog uploads, app queue actions and results enter Laravel’s organization-filtered audit log.



## Native policy support

The pilot requires Fully Managed Device Owner on Android API 31 or newer. All rollbacks use the phase’s versioned policy mechanism and Android readback. Null or mismatched observations leave the desired policy noncompliant. An unsupported USB disable request is not applied.

| Setting | Android API and minimum | Enforcement and recovery |
|---|---|---|
| Camera | `setCameraDisabled` / `getCameraDisabled`, API 14 | Sets effective camera access. Clearing removes this DPC’s restriction. |
| Unknown-source installation | `addUserRestriction` / `clearUserRestriction`, API 21, `DISALLOW_INSTALL_UNKNOWN_SOURCES` | Applies to the Android user. ADB and trusted app stores are excluded under Android’s documented semantics. |
| Screen capture | `setScreenCaptureDisabled` / `getScreenCaptureDisabled`, API 21 | Android enforces capture denial. Existing/new viewing sessions respect the restriction and the dashboard reports why. Original employee consent checks still apply when capture is allowed. |
| USB data signaling | `canUsbDataSignalingBeDisabled` and `setUsbDataSignalingEnabled`, API 31 | Requires support from the device hardware and Android build. Charging is outside this toggle. Rollback re-enables data signaling where supported. |
| Bluetooth/Wi-Fi configuration | `addUserRestriction` / `clearUserRestriction`, API 21, `DISALLOW_CONFIG_BLUETOOTH` / `DISALLOW_CONFIG_WIFI` | Restricts user configuration. It does not power radios off. Rollback removes the corresponding restrictions. |
| App install/uninstall | `DISALLOW_INSTALL_APPS` / `DISALLOW_UNINSTALL_APPS` via DevicePolicyManager, API 21 | The app queue also rejects operations that conflict with the current policy. The native restriction and dashboard result are verified separately. |
| Password complexity | `setRequiredPasswordComplexity`, API 31 | Android applies the default, low, or medium complexity threshold. The existing credential can remain insufficient until the user changes it. The DPC does not set or clear the user’s password. |
| Screen-lock timeout | `setMaximumTimeToLock` / `getMaximumTimeToLock`, API 8 | Selectable from 30 seconds to 30 minutes or default. The API reports Android’s effective maximum. Rollback removes this controller’s limit. |
| App suspension and lists | `setPackagesSuspended`, API 24 | Suspends only approved, identity-verified managed packages. Changes are reversible. Protected packages and any suspension Android refuses are not marked as applied. |

[Android DevicePolicyManager reference](https://developer.android.com/reference/android/app/admin/DevicePolicyManager) · [Android user restrictions reference](https://developer.android.com/reference/android/os/UserManager)

## Files

| Area | Files |
|---|---|
| Phase 4 backend additions | `app/Services/ApprovedAndroidApk.php`, `AndroidAppJobs.php`, `AndroidPolicySettings.php`, `app/Http/Controllers/Admin/AndroidAppController.php`, `app/Http/Controllers/Api/AndroidAppController.php` and the Phase 4 migration. |
| Integration | `app/Services/AndroidPolicySync.php`, `app/Http/Controllers/Admin/AndroidPolicyController.php`, `app/Http/Controllers/Api/AndroidPolicyController.php`, `DeviceEnrollmentController.php`, `app/Http/Requests/Api/SyncApplicationsRequest.php`, `app/Http/Controllers/Admin/AuditLogController.php`, `DeviceCommandController.php`, `DeviceController.php`, `ManagedAppController.php`, `ScreenSessionController.php`, `app/Models/ManagedApp.php`, `DeviceCommand.php`, `ScreenSession.php`, `routes/web.php`, `routes/api.php`, `config/android_management.php` and `.env.example`. |
| Dashboard | `resources/views/admin/apps/android-enterprise.blade.php`, linked from `resources/views/admin/devices/android-management.blade.php`. |
| Android | New `EnterprisePackages.kt` and `EnterpriseSecurity.kt`. Updated `Api.kt`, `AgentService.kt`, `AppInventory.kt`, `ManagedPolicySync.kt`, `SysInfo.kt`, `AndroidManifest.xml` and `res/xml/device_admin.xml`. |
| Verification | `tests/Feature/AndroidEnterpriseAppsTest.php`, `android-agent/app/src/test/java/com/company/deviceagent/EnterprisePackagesTest.kt`, this report and the Phase 4 evidence folder. |

### Acceptance limits

Signed release APK verification, physical Honor Pad 9 QR provisioning, physical-device application/security verification and live Windows screen-sharing are pending. The disposable test APK and agent used local development signing. OEM-specific installers may reject silent operations or require user interaction. APK upload uses the SDK tooling to verify a standalone APK and the signer pinned for its organization. Managed Google Play, split APKs, third-party MDMs, runtime permission management and kiosk mode are outside this phase.



## Test results and evidence

| ID | Expected result | Actual result and status |
|---|---|---|
| P401 | Run the additive migration without losing the existing enrollment or policy history. | **PASS.** SQLite shows the Phase 4 migration ran on a copy of the Phase 3 lab. The same enrolled Android 14 Device Owner remained usable. [Migration transcript](logs/P401_migration.txt) |
| P402 | Build the local agent and run Android unit regressions. | **PASS.** 19 JVM tests, zero failures or errors. Debug APK build succeeded. New tests require exact observed package version/signer and verify correct removal and suspension readback. [Android output](logs/P402_android.txt) |
| P403 | Validate actual APK and execute authorized install, block, unblock and group uninstall. | **PASS.** Valid signed APK uploaded and installed on Android 14. The agent observed correct signer/version and both suspension states. On group uninstall the app was absent, independently checked with Package Manager. Another organization received HTTP 404 for the catalog. [Native transcript](logs/P403_native.txt) |
| P404 | Preserve Windows setup, activity, lock, viewing and remote-support code. | **PASS, automated.** Windows and remote-support IPC suites passed. Live Windows sharing remains pending. [Windows output](logs/P404_windows.txt) |
| P405 | Run existing and Phase 4 Laravel tests, including authorization, integrity, offline dispatch and duplicate protection. | **PASS.** 161 tests and 2,002 assertions. The tests rejected bad digests and foreign organization/device access, checked private download authorization, rejected incorrect result readback, and verified unanswered app commands expired without redelivery. [Laravel output](logs/P405_laravel.txt) |
| P406 | Render the authorized dashboard with validated catalog, assignment controls, compliance and command results. | **PASS.** Headless Chrome rendered the actual redacted HTML response obtained through a session using certificate-validated HTTPS. The browser rendered a saved response for evidence. The underlying admin/API interactions ran against the live isolated lab. |
| P407 | Enforce app lists and security restrictions and roll them back. Capture denial must explain the policy. | **PASS.** Android reported active screen-capture, Bluetooth, Wi-Fi, install and uninstall restrictions. A capture request returned HTTP 422 with the policy-specific reason. App commands conflicting with restrictions or the allowlist returned HTTP 409. Native rollback cleared the settings. The final app cycle also synchronized the real package ID/version code in inventory. [Native transcript](logs/P403_native.txt) |
| P408 | Reject incorrect integrity inputs and preserve verification failures. | **PASS.** Incorrect digest and wrong declared version were rejected with HTTP 422. The first valid upload failed in the Windows signer launcher. Retesting through the SDK signer JAR verified the same signed artifact and safely completed native install. [Initial failure and retest](logs/P403_native.txt) |

| Evidence | Screenshot |
|---|---|
| Native install, suspend, resume and uninstall | ![P403 native deployment command output](screenshots/P403_Native_App_Command_Execution.png) |
| Final automated regression | ![P405 Laravel, Android and Windows test output](screenshots/P405_Automated_Regression_Results.png) |
| Catalog, deployment, security and compliance | ![P406 server-rendered dashboard from verified HTTPS](screenshots/P406_Enterprise_Android_Catalog.png) |
| Security rejection, rollback and package inventory | ![P407 native security and inventory readback](screenshots/P407_Native_Security_Rollback_And_Inventory.png) |
| APK validation failure and successful retest | ![P408 APK validation failure and retest](screenshots/P408_APK_Validation_Failure_And_Retest.png) |



### Additional security and signing retests

| ID | Expected result | Actual result and status |
|---|---|---|
| P409 | Enforce the selected screen-lock time and USB data policy on a supporting emulator, then restore defaults. | **PASS.** Android reported the five-minute lock limit and disabled USB data. Native rollback restored the default screen-lock time and available USB data. [Device transcript](logs/P403_native.txt) |
| P410 | Set low password complexity, report deficient credentials accurately, and clear the policy through rollback. | **PASS for policy configuration, noncompliance detection and rollback.** The initial Android readback did not expose the configured level. After separating configuration readback from credential sufficiency, Android reported level 65536 and Laravel correctly recorded noncompliance. Android reported default complexity after rollback. A credential satisfying the policy was not tested. [Device transcript](logs/P403_native.txt) |
| P411 | Reject a valid APK signed with an unapproved key for this organization. | **PASS.** A separate lab signer produced the same package/version with a correct file digest. The organization’s upload route rejected it with HTTP 422. [Signer rejection](logs/P403_native.txt) |

| Evidence | Screenshot |
|---|---|
| Migration | ![P401 additive migration on isolated SQLite](screenshots/P401_Isolated_Migration.png) |
| Native USB, lock timeout and password configuration/rollback | ![P409 and P410 real Android readback](screenshots/P409_USB_Lock_And_Password_Policy_Readback.png) |
| Native uninstall notification | ![Android 14 emulator displays Deleted by your admin for the disposable lab APK](screenshots/P409_Android14_Emulator.png) |

No production configuration or database was changed. No physical reset or wipe was performed. Phase 5 remains paused for review.

