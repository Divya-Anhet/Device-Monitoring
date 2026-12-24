# Phase 5 Android runtime permissions and kiosk

## Scope and baseline

Phase 2 enrollment and organization isolation, Phase 3 versioned policies and command tracking, and Phase 4 signed APK and security policy work were present in the workspace. Before edits, 161 Laravel tests passed, Android Gradle passed, and the Windows suite and IPC tests exited 0. Phase 5 reuses these modules and defaults off through ANDROID_EXPERIENCE_ENABLED. Phase 2 enrollment, Phase 3 policy and Phase 4 enterprise app flags must also be enabled in the lab.

## Implementation and operation

- In the authorized organization’s **Enterprise Android apps and security** page, use **Runtime permissions and kiosk** to create or publish a replacement version. The form replaces the selected version’s permission rules and kiosk settings while retaining its existing security settings. The API accepts 40 permission rules and eight kiosk apps.
- A permission rule uses the verified catalog package and current signer, manifest-declared dangerous permission, supported API and target SDK, and one of grant, deny or default. The DPC checks effective grants and the Android grant-state. Default releases the DPC override and leaves Android to determine the grant. Removing an earlier rule restores default via a local rollback journal. A device-wide camera restriction takes precedence and conflicts with a requested camera grant. Special permissions are excluded. The DPC leaves the device-wide automatic permission policy and Android consent prompts in place.
- Direct assignments take precedence over a group, as in Phase 3. Publish and assign an off version, roll back, or request remote deactivation for only the affected device. Recovery credentials are device scoped, returned once on issuance and excluded from the command payload and audit metadata. Obtain and securely retain a recovery code before activation. A live five-minute lease renews over authenticated HTTPS. A kiosk policy older than 24 hours cannot issue a lease. Publish a fresh revision to reauthorize after a local, remote or restart exit. Expired device commands cannot authorize kiosk without a current lease.
- The Device Agent acts as a launcher and administrator recovery surface. Single mode starts one approved app. Multi mode lists and launches the approved apps. Android Home stays enabled. Administrators can select supported Overview (multi only), notifications, system info and global actions. The DPC checks signer, installation, suspension, launchability, Lock Task state, approved package set and active flags. It journals the prior Lock Task state before changing it. A per-device recovery code can exit offline. The watchdog exits on lease loss or an unavailable app, and a restart restores the prior state. A defective app can be left through Home. App commands cannot block or remove an active kiosk policy target.
- Set kiosk to Off and release any forced app grants while the device can still check in before disabling the feature flag. Existing remote consent and Android privacy mechanisms remain in use. The lab used the existing Android debug trust configuration and a loopback-only HTTPS fixture.

## Native Android scope

| Permission class | Supported controls |
|---|---|
| Camera, microphone, coarse/fine location | Dangerous runtime permissions on API 23+. This Fully Managed integration requires API 31+ and uses the Android sensor-grant capability before allowing a grant. Device-wide restrictions still apply. |
| Contacts, phone and calendar | Explicitly supported dangerous manifest-declared permissions on API 23+, subject to Android package and device policy. |
| Bluetooth scan and connect | Dangerous runtime permissions on API 31+. |
| Post notifications | API 33+ and target SDK 33+ for this integration. |
| Special permissions | Accessibility Services, MediaProjection, and other special permissions stay outside the policy allowlist. |

[Android permission guide](https://developer.android.com/guide/topics/permissions/overview) · [DevicePolicyManager permission APIs](https://developer.android.com/reference/android/app/admin/DevicePolicyManager#setPermissionGrantState(android.content.ComponentName,java.lang.String,java.lang.String,int)) · [Notification permission](https://developer.android.com/develop/ui/views/notifications/notification-permission) · [Android Lock Task](https://developer.android.com/work/dpc/dedicated-devices/lock-task-mode)

## API and database

- Existing policy create/edit/rollback and device/group assignment routes accept settings.runtime_permissions (package, permission, state) and settings.kiosk (mode, packages, features). The dashboard uses POST /admin/android-policy/{org}/experience.
- POST /admin/android-policy/{org}/devices/{device}/kiosk-recovery issues the recovery code. POST with the kiosk-deactivate suffix suppresses authorization for the current assigned version. Both require HTTPS, the existing Super Admin role, and organization membership.
- POST /api/v1/devices/android-policy/sync with protocol 3 returns the versioned command and an independent kiosk authorization. The device’s kiosk-exit endpoint accepts a version ID and exit reason. Results use the existing policy command endpoint and record permission compliance, observed kiosk mode and errors. Older protocols continue existing policies that do not require Phase 5.
- Migration 2026_12_24_000003_create_android_kiosk_recoveries.php adds a per-device recovery digest and exited version. Existing policy version, assignment and device command tables are reused.

## Files

- Backend additions: app/Services/AndroidExperienceSettings.php, app/Services/AndroidKioskRecovery.php, and the migration above.
- Backend integration: app/Services/AndroidPolicySettings.php, app/Services/AndroidPolicySync.php, app/Services/AndroidAppJobs.php, admin AndroidAppController and AndroidPolicyController, API AndroidPolicyController, routes/web.php, routes/api.php, .env.example, and config/android_management.php.
- Android: ManagedKiosk.kt and ManagedRuntimePermissions.kt, with integration in AndroidManifest.xml, AgentService.kt, Api.kt, EnterprisePackages.kt and ManagedPolicySync.kt.
- UI and tests: resources/views/admin/apps/android-experience.blade.php and android-enterprise.blade.php, tests/Feature/AndroidExperienceTest.php, and ManagedKioskTest.kt.

## Android version limitations and pending physical-device items

- **API 31+ Fully Managed requirement:** Sensor runtime permission grants (`CAMERA`, `RECORD_AUDIO`, `ACCESS_COARSE_LOCATION`, `ACCESS_FINE_LOCATION`) require `canAdminGrantSensorsPermissions()` on Android 12 (API 31+) Fully Managed Device Owner.
- **Notifications (`POST_NOTIFICATIONS`):** Requires Android 13 (API 33+) and target SDK 33+ on the managed application.
- **Special permissions excluded:** `WRITE_SECURE_SETTINGS`, Accessibility Services, `MediaProjection`, and other special permissions remain excluded from the policy allowlist; existing Android consent prompts remain intact.
- **Location grant/deny ordering:** On Android 14, `ACCESS_FINE_LOCATION` must be denied before `ACCESS_COARSE_LOCATION` can be verified as denied.
- **Pending physical-device acceptance (NOT TESTED):** Physical-device acceptance testing, signed release APK verification, Honor Pad 9 QR provisioning, live Windows screen sharing, and password complexity acceptance with a qualifying credential remain pending for physical-device review.

## Test results and evidence

| ID | Expected result | Actual result and status |
|---|---|---|
| P501 | Verify Phase 2, Phase 3, and Phase 4 baselines remain intact before/after Phase 5 edits. | **PASS.** Pre-edit baselines passed (161 Laravel tests, Android Gradle, Windows + IPC). [Laravel baseline](logs/P501_laravel_baseline.txt), [Android baseline](logs/P501_android_baseline.txt), [Windows baseline](logs/P501_windows_baseline.txt) |
| P502 | Run additive Phase 5 migrations on isolated SQLite without losing prior enrollment/policy data, and start loopback HTTPS lab. | **PASS.** Migrations `2026_12_24_000001`–`000004` applied cleanly on isolated SQLite; Device Owner enrollment preserved. [Migration log](logs/P502_migration.txt), [Lab log](logs/P502_lab.txt) |
| P503 | Enforce runtime permission `deny`, `grant`, rollback to `deny`, and `default` on Android 14 emulator; reject special permissions with HTTP 422. | **PASS (after ordering fix).** Initial rollback to `deny` failed with `ACCESS_COARSE_LOCATION:effective_state_mismatch` (`P511`). After ordering `ACCESS_FINE_LOCATION` deny before `ACCESS_COARSE_LOCATION` in `ManagedRuntimePermissions.kt`, `DENY`, `GRANT` (independently verified via `dumpsys package`), rollback to `DENY`, `DEFAULT`, and HTTP 422 rejection of `WRITE_SECURE_SETTINGS` all passed. [Native log](logs/P503_native.txt) |
| P504 | Build updated Android debug APK and pass Android JVM unit tests. | **PASS.** `assembleDebug` and `testDebugUnitTest` (21 Android tests, 0 failures) passed after final edits. [Android build log](logs/P504_android.txt) |
| P505 | Verify single-app kiosk prerequisite (block activation without recovery code), Lock Task entry, and offline local administrator recovery under airplane mode. | **PASS.** Activation without recovery code returned `kiosk:recovery_or_lease_unavailable` (`P511`). With recovery code issued, single-app kiosk entered `LOCKED` Lock Task, rejected wrong code (`0`×32) under airplane mode, exited Lock Task with the valid recovery code, and reported `kiosk_exited` to Laravel. [Native log](logs/P503_native.txt) |
| P506 | Assign multi-app kiosk via department group, launch second approved app, and verify remote deactivation. | **PASS.** Multi-app kiosk (`org.example.kiosklab1`, `org.example.kiosklab2`) entered Lock Task, launched `Kiosk Lab 2`, and exited Lock Task on `POST /kiosk-deactivate` with `kiosk_exited` reported. [Native log](logs/P503_native.txt) |
| P507 | Verify reboot recovery, versioned `off` policy, suspended/missing app conflict handling, and cross-org isolation. | **PASS.** Emulator reboot cleared Lock Task and reported `kiosk_exited`; suspended and uninstalled apps prevented kiosk activation with `kiosk:app_missing_suspended_or_ineligible`; rollback restored normal navigation; cross-org recovery request returned HTTP 404. [Native log](logs/P503_native.txt) |
| P508 | Run full Laravel automated test suite including Phase 2–5 regressions, isolation, replay/expiry, and compliance. | **PASS.** `163 tests, 2044 assertions` passed after all edits. [Laravel log](logs/P508_laravel.txt) |
| P509 | Preserve Windows monitoring agent (`agent-node`) setup, activity, lock, screen manager, single-instance, and remote-support IPC tests. | **PASS (automated).** All `agent-node` unit tests and `test_remote_support_ipc.js` passed. Live Windows screen sharing remains pending. [Windows log](logs/P509_windows.txt) |
| P510 | Render authorized organization dashboard with runtime permissions, kiosk configuration, assignments, and command/deployment history. | **PASS.** Verified HTTPS dashboard HTML rendered with redactions. [Native log](logs/P503_native.txt) |
| P511 | Record observed failures and prerequisite rejections transparently. | **PASS.** Initial `ACCESS_COARSE_LOCATION:effective_state_mismatch` (resolved in `P503` retest) and `kiosk:recovery_or_lease_unavailable` prerequisite check documented. |
| P512 | Physical-device acceptance: Honor Pad 9 QR provisioning, signed release APK, live Windows screen sharing, qualifying password complexity credential. | **NOT TESTED.** Deferred to physical-device acceptance phase per approval scope. |

| Evidence | Screenshot |
|---|---|
| Isolated SQLite migrations | ![P502 local migrations](screenshots/P502_Local_Migrations.png) |
| Granted runtime permissions on Android 14 | ![P503 granted runtime permissions](screenshots/P503_Emulator_Granted_Runtime_Permissions.png) |
| Single-app kiosk on Android 14 | ![P505 single-app kiosk](screenshots/P505_Android_Single_App_Kiosk.png) |
| Single-app kiosk administrator exit home | ![P505 recovery home](screenshots/P505_Single_App_Kiosk_Recovery_Home.png) |
| Offline administrator recovery dialog | ![P505 offline recovery dialog](screenshots/P505_Offline_Recovery_Dialog.png) |
| Multi-app kiosk launcher on Android 14 | ![P506 multi-app kiosk](screenshots/P506_Android_Multi_App_Kiosk.png) |
| Second kiosk app launched in multi-app mode | ![P506 second kiosk app](screenshots/P506_Android_Second_Kiosk_App.png) |
| Automated regression results | ![P508 automated regression](screenshots/P508_Automated_Regression.png) |
| Organization permissions & kiosk dashboard | ![P510 permissions and kiosk dashboard](screenshots/P510_Permissions_Kiosk_Dashboard.png) |
| Observed initial failure & prerequisite check | ![P511 observed failures](screenshots/P511_Observed_Failures.png) |

No production configuration or database was modified. No physical device was factory reset or wiped. Phase 6 remains paused pending review.

