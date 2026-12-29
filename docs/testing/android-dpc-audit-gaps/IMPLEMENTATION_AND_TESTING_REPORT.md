# Custom DPC audit gap corrections

## Scope and decisions

The work extends the existing Laravel Custom DPC services and Android agent. The separate Website Management changes and their acceptance status are preserved. All verification uses synthetic records and the dedicated local Android 14 Device Owner emulator. Production deployment, live enrollment changes and physical-device acceptance are outside this run.

The approved kiosk default is 30 minutes offline. Organizations can choose 60–1800 seconds through `ANDROID_KIOSK_OFFLINE_SECONDS_BY_ORG`, a JSON object keyed by organization UUID. The hard maximum is 1800 seconds. The last authorized policy can resume after Android unlocks and the encrypted agent store becomes readable. The agent checks device identity, time bounds, available recovery, Device Owner, and app identity before it enters Lock Task. A device that remains offline cannot receive remote changes or certificate revocation. Changing the wall clock, missing app identity, expiry, unsupported startup, and OS launch failure are safety gates. No pre-unlock enforcement is promised. Older agents keep their previous five-minute lease path and must be upgraded for inventory app rules or continuity.

## Corrections

| Audit gap | Local changes |
|---|---|
| Signer governance | Added the organization certificate inventory, explicit scoped Super Admin approval/revocation, and audit history. Environment approvals remain valid without a database decision. An explicit revocation takes precedence. Upload and dispatch still verify manifest, digest, and signature. Policy delivery omits untrusted catalog identities, withholds affected kiosk leases and reports trust failure. Updated agents retract their forced grants before releasing permission management. A prior policy revision cannot restore signer trust. Revocation does not uninstall a package. Strict allowlist can suspend eligible entries that no longer match an approved app identity. |
| Application restriction coverage | Added installed-inventory selection and an explicit strict allowlist, while existing catalog allowlists retain their scope. Installed selections are bound to the chosen organization devices and identity evidence. The agent checks launchable non-protected installed apps, suspends unapproved identities and reconciles new apps during its monitoring loop. The enhanced policy is retained locally offline. System apps and platform-protected packages are outside strict enforcement. This is app-level Device Owner control. |
| Compliance | Added outdated-agent and stale-result states, per-package reasons for missing and changed identities and unsupported suspension, and signer-trust failures. Enforcement remains device-reported. The administrative desired configuration and actual returned result remain separate. |
| Recovery | New codes have a separate 24-hour expiry and rotate on issuance. The device remembers a consumed code digest, failed attempts and cooldown across activity/process recreation. Existing protected transport and audit of issuance and confirmed exit remain in use. An offline device can still use a previously cached code until the corresponding lease ends. Failed-attempt counters are local; a complete per-attempt server audit trail remains pending. |
| Bounded kiosk continuity | New agents persist a device- and assigned-version-bound authorization in encrypted storage. The existing Lock Task configuration still has a local restoration journal. The new lease uses a default 30-minute ceiling independent of policy publication age. Recoverable operation requires periodically rotating the recovery code. Devices leaving kiosk after lease expiry or other fail-safe exit require explicit reauthorization of kiosk; the legacy policy revision workflow remains available. |
| Delayed app result delivery | The agent records the authenticated command before acting, records the actual result before sending, and retries after reconnect. A restarted process observes package state rather than repeating a journaled operation. Laravel accepts a delayed result within seven days only if the timed-out command had been dispatched and has no newer command for the same package. Terminal conflict or successful receipt clears the agent journal. |

## Implementation inventory and API

- Migration `2026_12_29_000003_add_android_application_trust_and_recovery_expiry.php` adds `android_signer_decisions` and `android_kiosk_recoveries.recovery_expires_at`. Existing Website Management and installed kiosk migrations are part of the development tree.
- New `POST /admin/android-apps/{organization}/signers` accepts certificate SHA-256 as 64 hex characters, an approve/revoke boolean, explicit confirmation, and a reason. The existing enterprise app page displays the registry and recent decisions.
- The policy editor also accepts `app_inventory_device` or `app_inventory_group` with `app_inventory_packages`. Strict mode is `strict_allowlist`. Device protocol 3 advertises enhanced support, and managed heartbeat reports `managed_app_policy_v2`. The kiosk sync response for upgraded agents carries `server_time` and `recovery_expires_at`.
- Managed app result remains on the existing authenticated `/api/v1/devices/android-apps/{command}/result` endpoint. HTTP 204 acknowledges the result. HTTP 409 rejects a superseded result or one outside the supported reconciliation window.
- Laravel source: `AndroidSignerTrust.php`, `ApprovedAndroidApk.php`, `AndroidAppJobs.php`, `AndroidKioskApplications.php`, `AndroidPolicySettings.php`, `AndroidExperienceSettings.php`, `AndroidPolicySync.php`, `AndroidKioskRecovery.php`, Android app/policy controllers, heartbeat controller, routes, config, and the existing Android catalog, policy and compliance views.
- Android source: `AgentService.kt`, `Api.kt`, `Store.kt`, `ManagedProvisioning.kt`, `EnterprisePackages.kt`, `EnterpriseSecurity.kt`, `ManagedPolicySync.kt`, `ManagedRuntimePermissions.kt`, `ManagedKiosk.kt`, and the kiosk boot receiver declaration. The QA runner and Laravel experience, inventory, app job, and reporting tests cover changed contracts.

## Deployment and rollback

1. Verify the exact release code and existing authorized APK signer against the installed client. Build the agent with the approved staging HTTPS origin. The local QA build uses the reserved `https://qa.example.test`. A Windows agent update is unnecessary for these DPC changes.
2. Back up data and exercise schema upgrade on a representative deployment-engine version first. Apply the Laravel code and additive migration during the staging window. Rebuild Vite and refresh config through the existing deployment workflow. Keep approved environment signer configuration alongside the new registry.
3. Install on one authorized QA device and synchronize inventory. Test signer approval and revocation across upload, permission grants, both kiosk modes and policy rollback. In strict mode verify both catalog and already-installed targets, a newly installed unapproved app, and protected components.
4. Test expired and used recovery codes, wrong-code cooldown across process recreation, offline recovery, restart within the authorized window, expiry, remote deactivation and newer-policy replacement. Verify real DPM/Lock Task state and dashboard acknowledgements. Exercise interrupted app delivery and delayed results with the same device identity.
5. Roll back behavior through a verified policy release or Off version while the devices can check in. Confirm app availability and kiosk exit before reverting agent or server code. Preserve signer revocations by reconciling them into the fallback configuration before removing the registry. Keep its rows and audit history backed up. A schema down migration removes current signer decisions and recorded recovery expiry.

## Outstanding staging acceptance

1. In Devices, open the authorized Android QA record. From Enterprise Android Apps and Security, review the test organization's **APK signing certificates**. Confirm the expected SHA-256 with the app owner. Approve it with a reason, upload the harmless signed test APK, deploy it to the authorized QA device, and check the deployment history for the actual verified install. Revoke the signer with a reason and try a new deployment and a rollback to a policy using the signer. Both must continue to honor revocation. Capture decisions, audit entries, and package-level failures.
2. In the same organization, edit **Security policy**, select **Strict allowlist**, and choose an installed app from the current device inventory. Apply the policy. Open both the allowed and the excluded app on Android. Install a different harmless app using the approved QA workflow and prove that reconciliation suspends it. Remove the assignment and prove that Android restores packages suspended by the agent. Capture the device and dashboard results.
3. In **Runtime Permissions and Kiosk**, assign a kiosk policy and issue a fresh recovery code. Disconnect the dedicated QA device before restarting it. Capture the active kiosk before reboot, after normal Android unlock, and at lease expiry. Try a consumed and expired code and repeatedly submit incorrect codes. Verify cooldown survives app/process recreation. Rotate the code while the QA device is offline and confirm that the old cached credential is bounded by its existing lease. Never capture the actual code or QR.
4. Dispatch one QA install or uninstall, let the device receive the command, then interrupt connectivity before the result POST. Verify OS package state, reconnect the same authorized device, and check that command history receives one correct completion result. Repeat with a newer command for the same package to verify stale-result rejection. Capture OS state and report state for both runs.

## Evidence and qualification

The dashboard capture uses the actual authenticated Laravel route with isolated QA data. Historical live reports do not qualify the new behavior. Tests in this section were run on December 29, 2026.

| Case | Expected and actual result | Status |
|---|---|---|
| DPC-LAR-01 | Organization-scoped signer decisions override configuration pins, reject unauthorized access and refuse revoked identities during policy delivery and rollback. Verified by the Laravel regression suite. The authenticated catalog also displayed a configured decision and a revoked decision for the synthetic organization. | PASS |
| DPC-LAR-02 | Enhanced inventory rules preserve identity validation and prevent delivery to unsupported agents. Stale results remain distinct from applied results. Late app callbacks are idempotent and cannot supersede newer commands. Verified by Laravel fixtures that exercise the device APIs. | PASS |
| DPC-AND-01 | On the Android 14 QA Device Owner emulator, strict allowlisting should suspend the unapproved QA package. Android PackageManager confirmed suspension, accessibility of the approved app, and protection of the agent. Removing the restriction restored the unapproved QA app. | PASS |
| DPC-AND-02 | Reboot with a still-valid authorized lease should restore Lock Task after unlock. The first native test ended its instrumentation before reboot and checked the OS afterward. It showed `mLockTaskModeState=NONE` and a Bluetooth crash overlay. This run did not establish restoration. The controlled follow-up confirmed `LOCKED` before reboot but initially still observed `NONE`. ActivityManager showed the kiosk Home activity stalled during startup while the restore worker waited for the new activity to enter Lock Task. The fix keeps restoration work off the activity thread and guards concurrent restoration. | FAIL before startup correction |
| DPC-AND-06 | After correcting the startup race, the exact rebuilt QA APK was installed on the dedicated AVD. At 17:09:01 IST Android reported `mLockTaskModeState=LOCKED` before reboot. At 17:10:29 IST after boot, Android again reported `LOCKED` with `org.example.kiosklab1/.Sample` as the resumed activity. The reserved QA origin supplied no new authorization during this test. The System UI ANR recurred after boot, so the OS state passed while clean post-boot usability still needs a representative device check. The native fixture used a five-minute lease; Laravel tests separately verified the 30-minute default. | PASS |
| DPC-AND-03 | Restart a management app command mid-operation, restore connectivity, and observe one delayed result with package-state verification. Backend delay and supersession paths were tested. A native network-outage exercise is still required. | NOT TESTED |
| DPC-AND-04 | Offline local recovery should reject expired and consumed codes and preserve wrong-attempt cooldown. Android unit tests and the implementation cover parts of the flow. The complete offline restart/recovery scenario is pending. | NOT TESTED |
| DPC-DB-01 | Fresh migration, latest correction rollback and reapply on SQLite and MariaDB. SQLite passed. MariaDB 10.4.32 with explicit timestamp defaults passed. A fresh run with legacy timestamp defaults stopped at the separate Website Management migration with `Invalid default value for received_at`, before reaching this migration. | PASS with stated MariaDB configuration; FAIL with legacy defaults |
| DPC-REG-01 | Complete Laravel regression on isolated fixtures: `OK (195 tests, 2548 assertions)`. | PASS |
| DPC-REG-02 | Android unit tests: 24 tests, 0 failures. Gradle built both debug APKs. | PASS |
| DPC-REG-03 | Windows regression scripts: 14 passed. Vite build: 62 modules transformed. | PASS |
| DPC-AND-05 | Native single/multi/mixed regression on the final QA APK. The runner launched Kiosk Lab 1, but the Android System UI ANR became the foreground window and the single-app assertion timed out. Multi-app and mixed steps did not run in this attempt. A second attempt exposed the test fixture reusing a consumed recovery code. After assigning a fresh test code to each lease, the full native single-app, multi-app, and mixed-source test passed, including unauthorized Settings launch rejection, authorized local exit, and remote-policy Off. The same test passed again on the exact rebuilt APK after the System UI overlay was dismissed. Android confirmed `mLockTaskModeState=NONE` after deactivation. | PASS on retest |
| DPC-PROD-01 | Physical device, production release signer, live acceptance, and OEM-specific restart checks. | NOT TESTED |

![Signer governance in the authenticated synthetic QA dashboard](screenshots/DPC-LAR-01_signers.png)

![Original reboot diagnostic on the local Android 14 Device Owner emulator](screenshots/DPC-AND-02_reboot_diagnostic.png)

![Restored QA app with the emulator System UI ANR overlaid after reboot](screenshots/DPC-AND-06_reboot_retest.png)

![Android System UI ANR masking the QA app during the kiosk regression](screenshots/DPC-AND-03_kiosk_foreground_timeout.png)

![Home screen from the earlier retry using a consumed fixture recovery code](screenshots/DPC-AND-04_kiosk_retry_diagnostic.png)

![Single-app kiosk running an already-installed QA app](screenshots/KIOSK-AND-01_single_installed.png)

![Second approved QA app in multi-app kiosk](screenshots/KIOSK-AND-03_multi_second_app.png)

![Mixed inventory and catalog kiosk launcher in the Android QA test](screenshots/KIOSK-AND-05_mixed_launcher.png)

## QA artifact

`dist/DeviceAgent-1.0.7-dpc-audit-gaps-qa-debug.apk` is the verified QA-signed build for `com.company.deviceagent`, version 1.0.7 (8), compiled for the reserved origin `https://qa.example.test`.

- APK SHA-256 `789b63c4990d7667096af445ad34497f0bcb784b8140230e7d4db507762efa17`.
- Debug signer SHA-256 `5880c8c49a0d98c9190cf8349ffe0a60e71dfe2035901c37292ffc5e734b14d2`.
- Build tasks `:app:testDebugUnitTest`, `:app:assembleDebug`, and `:app:assembleDebugAndroidTest` succeeded. Use the Gradle property `-PSERVER_URL_DEBUG=https://qa.example.test` for the isolated fixture build. The instrumented kiosk test selects `-PQA_INSTRUMENTATION_RUNNER=com.company.deviceagent.KioskSourcesInstrumentation` and is guarded to Android 14, the emulator, the QA URL and a Device Owner. Release signer compatibility and live in-place update are pending.

## Readiness

Hold production acceptance pending native delayed-result delivery and recovery abuse tests, and acceptance of the exact release build on representative physical devices. The local Android 14 reboot check passed after the startup correction. Failed local recovery attempts persist on the device. Export to the server audit log is still pending. The Website Management feature has its own pending acceptance tests.

## Android platform references

- [Device Policy Manager package suspension and protected packages](https://developer.android.com/reference/android/app/admin/DevicePolicyManager#setPackagesSuspended(android.content.ComponentName,java.lang.String%5B%5D,boolean))
- [Android Direct Boot and credential-encrypted storage](https://developer.android.com/privacy-and-security/direct-boot)
