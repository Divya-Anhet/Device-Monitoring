# Android kiosk application selection

## Baseline and scope

The audit started on branch `Yash-dm` at `ef55401b`. The separate Website Management work was already in the working tree. Kiosk changes reuse the existing Android policy editor, installed-app inventory, catalog approval, command tracking, Lock Task implementation and recovery leases. The old picker and publication rules only accepted catalog package IDs. The inventory already carried package and version information, but lacked signer and kiosk eligibility evidence.

## Implementation

- **Selection.** Under **Enterprise Android Apps and Security → Runtime permissions and kiosk**, choose a device or group and load its inventory. Search by label or package, filter by source, and select installed apps or catalog apps. Packages shown in both sources have one row and one source choice. The picker shows installed versions, system/user status, synchronization time, signing fingerprint, group coverage and per-device eligibility. Catalog rows show the approved version and the most recent matching visible deployment status.
- **Explicit installed-app approval.** Publishing an installed selection approves the package and observed signer/version only for the selected devices. Group installations must agree on signing identity. Each member keeps its own observed version. A new group member needs fresh approval for installed-policy packages before it is eligible. Stale, missing, protected, disabled, non-launchable or unsigned inventory cannot authorize an installed selection.
- **Catalog apps.** The existing APK upload, manifest parsing, signer allowlist, checksum verification and separate deployment commands remain in use. Mixed-source policies pin the selected catalog package version and current approved signer. Laravel issues a lease only after the target's recent inventory shows that exact identity. Publishing a mixed policy queues no install.
- **Device enforcement.** Android rechecks Device Owner privileges, package syntax, package identity, installation, suspension and launchability before enabling Lock Task. Curated launchable system packages are eligible for explicit selection. Settings, launchers, active administrators, input methods, the Device Agent and other recovery components stay protected. The original native recovery launcher and supported Lock Task flags are reused. Android exits safely if the prerequisites disappear.
- **Versioning and reports.** The existing immutable policy versions, optimistic edit check, device/group assignment precedence, rollback, recovery and command reports remain in use. Compliance distinguishes inventory readiness, desired mode and device-confirmed enforcement. Audit results include the selected package and source, policy version and observed state. Older agents receive an incompatibility response and no lease for enhanced policies.
- **Restart behavior.** The existing reboot watchdog restores pre-kiosk settings and reports the restart exit. To re-enter, publish and synchronize a fresh authorized revision. Continuous kiosk enforcement across a restart remains a gap against the requested acceptance criteria. This keeps the existing recoverable restart behavior.
- **Scope limits.** Installed-app icons are unavailable because the existing inventory carries no icon data. System-app support is limited to the reviewed package list in the server and Android sources. Verify OEM-specific apps separately. Device inventory is refreshed every 15 minutes for managed devices and can authorize a selection for 30 minutes after synchronization.

## Migration and payload changes

Migration `2026_12_29_000002_add_kiosk_identity_to_application_inventory.php` adds a nullable JSON column, `device_installed_applications.kiosk_identity`. Existing inventory rows remain valid. Windows and older agents can continue sending the existing application payload.

- Authenticated `POST /api/v1/devices/applications` accepts optional `kiosk_identity` per Android app, with `signer`, `system` and `eligible`. The backend uses its own synchronization timestamp and the authenticated device ID.
- `POST /admin/android-policy/{organization}/policies` and policy update accept `kiosk_installed` alongside the normal `settings.kiosk.packages` and exactly one `kiosk_inventory_device` or `kiosk_inventory_group` for installed selections. The existing `/experience` form submits the combined picker. Laravel creates the immutable selection evidence from its authenticated inventory. Signer and version pins cannot be provided by the caller as policy settings.
- Existing `POST /api/v1/devices/android-policy/sync` protocol 3 accepts `installed_kiosk: true`. Enhanced command entries carry `package`, `source`, `signer`, `version_code` and `availability`. An older agent receives `kiosk_compatibility: agent_update_required` for an enhanced version. Existing catalog-only policies retain their original command format.
- The organization-scoped Android compliance report and CSV include desired mode, observed enforcement, package and source, application readiness and management sync time. Kiosk audit uses the existing policy result and administrative audit records.

## Files

| Area | Changes |
|---|---|
| Laravel inventory and policy | `SyncApplicationsRequest.php`, `DeviceEnrollmentController.php`, `DeviceInstalledApplication.php`, `AndroidPolicySettings.php`, `AndroidExperienceSettings.php`, new `AndroidKioskApplications.php`, `AndroidPolicySync.php`, `AndroidKioskRecovery.php`, both Android policy controllers, and the additive inventory migration |
| Dashboard and reporting | Admin `AndroidAppController.php`, `ReportController.php`, `android-experience.blade.php`, new `android-kiosk-choices.blade.php`, Android compliance and kiosk audit views |
| Android | `AppInventory.kt`, `Api.kt`, `AgentService.kt`, `EnterprisePackages.kt`, `ManagedKiosk.kt`, new `KioskInventory.kt` |
| Tests | New `AndroidKioskInventoryTest.php` and separate signed QA instrumentation runner `KioskSourcesInstrumentation.kt` under the Android test source set, the optional Gradle QA runner switch, and collision-free employee IDs in `DeviceManagementTest.php` |
| Evidence | This report, local evidence under `screenshots/`, and the signed QA debug APK recorded below |

## Deployment and rollback checklist

1. Review the change and back up the staging database. Run migrations against an isolated staging copy, verify application inventory and catalog uploads, and rebuild the dashboard frontend.
2. Build and sign the QA agent for the trusted HTTPS staging host using the authorized existing signing identity. Deploy Laravel and migrate before updating a dedicated Android QA device. Confirm the installed signature if upgrading in place.
3. Wait for a fresh inventory entry in the dashboard. Confirm organization, Device Owner status, device UID and recovery code availability. Assign a test kiosk policy only after the target device and all chosen packages are verified.
4. To roll back a policy, publish **Off** or restore the desired prior version. Confirm the observed Lock Task state is off and ordinary navigation works. Use the existing remote or authorized local recovery if needed. A prior installed-app policy will require its stored identities to still match current inventory.
5. Roll back the app and server only after enhanced kiosk policies are released on affected devices. Retain the additive column during the initial rollback window. Dropping it discards the kiosk inventory evidence. It does not restore the previous desired or enforced kiosk environment.

## Manual staging or live QA checklist

All steps below apply to an explicitly authorized QA Device Owner device. Use the current signed staging client, existing enterprise test account and harmless applications.

| ID | Procedure | Expected result and evidence |
|---|---|---|
| KIOSK-01 | Open **Enterprise Android Apps and Security → Runtime permissions and kiosk**. Load a QA device. Select one eligible installed app and publish a single-app version. Issue recovery securely and assign the policy. | Dashboard shows the package and Installed inventory source. The device opens the app in managed Lock Task. Capture the intended app and dashboard confirmation. Try an unapproved app and verify it does not become usable. Exit with the recovery mechanism. |
| KIOSK-02 | Publish a multi-app version with two eligible already installed apps. Assign it. Open each through kiosk Home and then publish Off. | Only permitted apps are available through kiosk navigation. The two selected apps open and switch. Normal launcher returns on Off. Capture both app screens and final status. |
| KIOSK-03 | Select one installed app and one different catalog app that is not installed. Assign the mixed policy and check the status before and after approved deployment. | Activation waits on the missing catalog app. Deployment continues using signer and checksum validation. Once fresh inventory matches the approved version, kiosk can activate. Record allowed apps and a single row per package. |
| KIOSK-04 | Select a scoped QA group containing two devices with different app readiness. Compare device counts, try publication, and repeat after remediating inventory. | Missing or stale installed members are named in validation. A device without authorization or a matching catalog installation receives no enhanced kiosk lease. |
| KIOSK-05 | Verify invalid, stale, protected, disabled, unsigned, foreign and missing inventory, empty selection, single with two apps, group mismatch, old agents, and unauthorized policy edits. | Rejections are visible and the QA device remains recoverable. Capture redacted errors. |
| KIOSK-06 | Exercise remote deactivation, offline administrator recovery, incorrect code, lease expiry, renewal, reboot and policy rollback. | Correct recovery code exits. A stale lease exits. A reboot follows the documented recovery-on-restart behavior. Restore prior approved configuration after the test. |
| KIOSK-07 | Run catalog-only policy and supported enrollment, telemetry, consent and browser regressions in staging. | Retain evidence of actual device behavior and separate it from local automated results. |

## Verification record

| Check | Result | Evidence |
|---|---|---|
| Dashboard | PASS | The authenticated Laravel route rendered the combined picker with isolated SQLite data. |
| Frontend | PASS | Vite built all 62 modules. |
| Database | PASS | Fresh migration, rollback of the new kiosk metadata migration, and re-migration succeeded on a disposable SQLite file. Readback confirmed the restored column. |
| Laravel full suite | PASS | 193 tests and 2,514 assertions. Earlier runs exposed an audit closure capture error, an exact-second provisioning assertion and collisions between fixed employee fixture IDs and the existing factory counter. The corrected suite passed with the production ticket behavior unchanged. |
| Android build and unit suite | PASS | Signed debug APK built successfully and the existing 24 Android JVM tests passed. |
| Windows regression suite | PASS | All 14 scripts passed on rerun, including the existing Website Management tests. An earlier run stopped at the Windows 401 service test's heartbeat timing assertion. |
| Native single-app Lock Task | PASS | The already-installed system Clock opened in Device Owner Lock Task with the expected package set. The test rejected an incorrect signer and an unapproved Settings launch, rejected an incorrect recovery code, and confirmed the authorized local recovery returned Lock Task to Off. |
| Native multi-app Lock Task | PASS | The native runner verified Locked mode and the expected package set, opened the installed Clock and Lab 2 through the kiosk launcher, rejected an unapproved Settings launch, and confirmed return to normal navigation. |
| Native mixed-source Lock Task | PASS, local fixture | Android opened catalog-identified Lab 2 alongside the installed Clock and confirmed deactivation. Lab 2 was already present as an authorized signed QA fixture. Laravel separately verified that missing catalog inventory withholds a lease and that inventory with the approved signer and version permits it. A full staged deployment-to-kiosk run is pending. |
| Device Owner restart recovery | PASS | A reboot of the dedicated emulator preserved Device Owner and returned Android to `LOCK_TASK_MODE_NONE`. Continuous Lock Task after reboot remains outside the implemented behavior. |
| Live and physical acceptance | NOT TESTED | Staging HTTPS dashboard-to-agent synchronization, live deployment and physical-device acceptance remain pending. |

[Laravel regression transcript](logs/Laravel_Regression.txt) · [Windows regression transcript](logs/Windows_Regression.txt)

![Authenticated kiosk picker using isolated QA records](screenshots/KIOSK-LAR-01_combined_picker.png)

![Installed Clock in verified native single-app Lock Task](screenshots/KIOSK-AND-01_single_installed.png)

![Native multi-app launcher with Clock and Lab 2. The test environment's System UI timeout blocked interaction in this capture.](screenshots/KIOSK-AND-02_multi_installed.png)

![Native mixed-source launcher with the installed Clock and catalog Lab 2. The test environment's System UI timeout blocked interaction in this capture.](screenshots/KIOSK-AND-05_mixed_launcher.png)

![Lab 2 opened during the passing multi-app Lock Task retest](screenshots/KIOSK-AND-03_multi_second_app.png)

![Catalog-identified Lab 2 opened during the passing mixed-source Lock Task retest](screenshots/KIOSK-AND-04_mixed_catalog_app.png)

[Native single-app transcript](logs/Native_Single.txt) · [Native multi-app transcript](logs/Native_Multi.txt) · [Native mixed-source transcript](logs/Native_Mixed.txt)

Evidence captured on 29 December 2026 in the dedicated Android 14 QA emulator. Early runs stopped at the emulator's Android System UI timeout. The final interactive runs used the normal **Wait** control when the timeout appeared. The signed QA build came from the current working tree, including the separate existing Website Management changes.

![Emulator system timeout diagnostic during the first native Clock run](screenshots/KIOSK-AND-98_android_system_dialog.png)

**QA build** `dist/DeviceAgent-1.0.7-kiosk-selection-qa-debug.apk`, package `com.company.deviceagent`, version `1.0.7` (code `8`), server `https://qa.example.test`. APK SHA-256 `7DD24DA7A12302C1F02902DA73420E482DEEFBF61B774D8CE201EF8B340F398F`. Debug signing certificate SHA-256 `5880c8c49a0d98c9190cf8349ffe0a60e71dfe2035901c37292ffc5e734b14d2`. Rebuild for the approved staging hostname before staged synchronization tests.

The remaining staging and physical acceptance checks are estimated at one to two QA days after the test environment is available. Continuous kiosk across restart requires separate design and implementation work before it can qualify.

## Android reference

[Android Enterprise Lock Task Mode](https://developer.android.com/work/dpc/dedicated-devices/lock-task-mode)
