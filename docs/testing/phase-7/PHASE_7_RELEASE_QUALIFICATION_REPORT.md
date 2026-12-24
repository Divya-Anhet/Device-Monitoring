# Phase 7 release qualification and production readiness

## Decision

**Production release: NO-GO.** Phase 7 tests the current Custom DPC implementation. The approval scope covers qualification only. The project remains on Option 2. Release signing, confirmation of the target provisioning route, physical acceptance, the exact deployment database engine and live Windows validation are release gates. Phase 8 awaits review and approval.

## Baseline and environments

Reviewed the Phase 6.1 correction report and the consolidated audit before rerunning tests. Qualified the current working tree on branch `Yash-dm` at `46712961`, including local tracked modifications and untracked DPC files. The tested tree has no immutable release identifier for all these changes. For release, identify the reviewed source revision and build from a clean checkout.

- Automated tests used in-memory SQLite, Windows loopback/DPAPI fixtures and Android build/test tooling.
- Migration round trips used newly created disposable databases. MariaDB was bound to loopback on an isolated port and used a separate data directory.
- Native Android checks use an already-provisioned Android 14 AOSP emulator, a debug APK, and local QA HTTPS with its scoped trust configuration.
- The installed Windows service was inspected previously and is visible as running under LocalSystem. This phase exercises separate test processes. Live Windows screens, the physical Honor Pad 9, and the live server are distinct acceptance environments.
- This phase adds report and evidence files only. It includes no application source change or deployment.

[Phase 6.1 correction report](../phase-6-corrections/PHASE_6_CORRECTIONS_AND_RETESTING_REPORT.md) · [Independent consolidated audit](../final-technical-audit/PHASE_1_TO_6_FINAL_TECHNICAL_AUDIT_REPORT.md)

## Production provisioning and artifact eligibility

Google states that new custom DPC registrations using the Google Play EMM API are closed. Its enrollment allowlist guidance also states that unapproved DPC installation can be blocked during enterprise enrollment. Verify the approval applicable to the exact package, signing identity, distribution method and target Google-certified device. The company's self-hosted APK route, an Android platform Device Owner result in AOSP and a production enrollment approval are separate checks. A QR payload passing Laravel validation proves the payload is correctly structured and uses the configured signer checksum. It does not establish approval or OEM behavior.

[Google EMM registration policy](https://developers.google.com/android/work/play/emm-api/register) · [Google approved DPC allowlist and approval guidance](https://support.google.com/work/android/answer/16694822?hl=en) · [Google provisioning guide](https://developers.google.com/android/work/play/emm-api/prov-devices)

The project release build has no authorized signing configuration provisioned in this workspace. No authorized signing material or reference certificate was supplied. The local release-variant check uses a reserved placeholder HTTPS URL. That APK is a diagnostic artifact. A release operator must build again for the approved QA host and use the authorized signing service or keystore. The report does not treat the debug signing identity or a compile-only release variant as an authorized release.

## Release risks and follow-up

| Priority | Finding | Release action |
|---|---|---|
| Blocker | Missing verified signer, physical tablet, provisioning approval and live attended Windows acceptance | Complete the manual gates before qualifying a release candidate. |
| Blocker if wipe is required | Managed pilot command endpoint rejects wipe. The guarded legacy Android path reports success before requesting the OS wipe. An accepted command cannot prove the device reset. | Keep wipe disabled for the release candidate. If wipe is in release scope, correct status semantics and separately authorize a wipe test on an empty isolated device. |
| Resolved (was High) | Device authentication middleware previously updated `last_seen_at` before the heartbeat computed `$wasOffline`, leaving reconnect status logs as `offline`. | Fixed by recording `device_was_offline` prior to updating `last_seen_at` and checking the latest `offline` status log on heartbeat, with a regression test in `DeviceEnrollmentTest`. |
| Medium | Custom app group dispatch targets current group members once. Placement masters and legacy unbound visibility follow the shared design. | Confirm those product scope decisions before claiming persistent managed-group reconciliation or full tenant isolation of shared masters. |
| Medium | Extended Android restrictions persist in the OS if the delivery feature is switched off before an off/rollback version reaches devices. | Document that inactive policies must first be published and confirmed on all affected devices, including devices reconnecting after downtime. |

Source review supports these observations. The authentication tests cover issued and revoked device credentials, HTTPS enforcement for managed endpoints, administrator roles, and cross-organization command and export rejection. The dashboard and tests deliberately return some one-time credentials to authorized parties, such as the original enrollment response. The review did not exercise a complete production logging pipeline or capture real bearer headers. Inspect production-equivalent reverse-proxy, application and error logs using only synthetic credentials before signing off.
## Manual acceptance instructions

### M01 — Authorized signed QA artifact and TLS

1. On the Windows build workstation, obtain the approved HTTPS QA URL and the expected SHA-256 fingerprint from the release owner. Use the organization's signing service or an authorized local keystore through its approved secret mechanism. Keep keys and passwords out of chat, terminal output, shell history, source control and evidence.
2. Build the release variant from the reviewed release revision. In PowerShell, set `$env:ANDROID_SERVER_URL_RELEASE='https://<approved-qa-host>'`, enter `android-agent`, and run `.\gradlew.bat :app:assembleRelease`. Use the authorized pipeline to align and sign the resulting release APK. When using the Android SDK tools manually, have the signer run `zipalign -p -f 4 app-release-unsigned.apk app-release-aligned.apk` followed by `apksigner sign --ks <authorized-keystore> --ks-key-alias <approved-alias> --out app-release-signed.apk app-release-aligned.apk`, entering credentials through the approved prompt or secret provider.
3. Run `apksigner verify --verbose --print-certs app-release-signed.apk`, `aapt dump badging app-release-signed.apk` and `Get-FileHash .\app-release-signed.apk -Algorithm SHA256`. Expect successful signature verification, package `com.company.deviceagent`, a signing certificate matching the release reference, and an artifact digest. Record the package, version and pass result. Store the approved certificate fingerprint internally.
4. In QA only, host that exact approved APK on HTTPS with a complete trusted certificate chain. Configure `APP_URL`, `ANDROID_MANAGEMENT_ENABLED`, `ANDROID_AGENT_APK_URL` and `ANDROID_AGENT_SIGNATURE_CHECKSUM` through the standard configuration workflow. Use the Base64URL-encoded SHA-256 of the signing certificate DER without padding for the signature checksum. The APK file digest is a separate value. On the Honor tablet, verify the QA URL and signed APK download in Chrome without a TLS warning or override. Capture the QA page and signed artifact verification with private details masked.

### M02 — Honor Pad 9 Fully Managed provisioning

1. On the laptop, have the release owner confirm the selected production/private provisioning route and approval status. Create or select the dedicated Android QA device record in the authorized organization. Keep the physical tablet backed up and use a tablet already at Setup Wizard, or schedule a separately approved reset if necessary.
2. In the QA dashboard open **Devices → QA tablet → Android Management Enrollment**. Generate the Fully Managed QR and keep it visible only to the authorized tester. On the tablet, open the OEM-supported QR provisioning entry point from Setup Wizard, connect to QA Wi-Fi, and scan the ticket. Review and accept the enterprise setup screens. If Google Play Protect or the OEM blocks enrollment, stop and record the exact error.
3. Wait for the APK to download and Setup Wizard to complete. In the dashboard verify **Awaiting Check-in** changes to **Enrolled**, **Device Owner** is **Yes**, and capabilities and last sync populate. Compare the device UID with the original QA record. Use `adb shell dpm list-owners` from the laptop only if the test organization's settings authorize ADB on that tablet. Photograph Setup Wizard screens if screenshots are unavailable. Mask the QR, active tickets and employee names.
4. Separately verify an expired ticket and a replaced ticket on an isolated QA fixture. Expect a clear rejection and keep the active test device enrolled. Use automated coverage as a baseline and record any physical behavior separately.

### M03 — Android application, security and attended support

1. On the laptop, open the enterprise app catalog for the QA tablet's organization. Upload an approved signed QA app. Run **Install**, **Block**, **Unblock** and **Uninstall** against the QA tablet. After each action compare command history with actual package presence or suspension on the tablet. Capture final statuses and on-device behavior.
2. Publish and assign supported permissions, screen capture, camera, installation restrictions and separate single/multi-app kiosk policies. Verify observed status in compliance. Walk the kiosk lease from awaiting confirmation to confirmed, then perform authorized local exit and remote deactivation, including an offline recovery test. Verify rollback and record each observed state. Keep the administrative recovery secret off screenshots.
3. Assign a password complexity level through the QA policy. With no qualifying lock, expect noncompliance. On Honor, use **Settings → Security** or the OEM's screen-lock page and set an authorized qualifying credential. After recheck expect compliance, then rollback and verify normal unlock and recovery. Capture the status only, never the credential or keyboard entry.
4. Issue **Lock** then **Unlock** from the QA device detail and verify the project control plus normal Android keyguard behavior. Issue **Restart** while the QA device is idle and verify a real reboot and a post-boot success update. Keep **Wipe** disabled. If release scope includes wipe, route it through a separately approved destructive test plan using an empty, isolated device and explicit go/no-go.
5. On separate admin and employee endpoints, request **Screen View** with consent. On the tablet deny one request and verify zero frames. Start a new request, accept both employee consent and Android's system sharing prompt, verify a moving frame, then stop from the tablet. Repeat with an approved screen-capture-blocking policy and ensure frames are prevented. For remote control use **Remote Support**, accept the attended request in the approved RustDesk client, verify a benign interaction, and disconnect. Capture the initiation, approval, active result and stop, with RustDesk credentials covered.

### M04 — Windows installer, recovery and attended support

1. On a dedicated Windows QA endpoint or disposable Windows VM, install the approved installer directed at staging. In an elevated PowerShell window verify `Get-Service DeviceMonitoringAgent`. Enroll with an authorized QA ticket and check that device inventory, online status, activity and telemetry appear in Laravel.
2. On the QA dashboard revoke that fixture's token. In the QA workstation verify that the agent stops authenticated retries and keeps the configured build file and log. Use the installed service's authorized `DeviceAgentService.exe --re-enroll` workflow from elevated PowerShell, enroll with a newly authorized QA ticket and verify a fresh heartbeat. Capture SCM status and sanitized retry/recovery events. Do not display credentials, DPAPI blobs or configuration contents.
3. On the laptop dashboard request screen view with **Skip consent** unchecked. On the Windows endpoint first deny and verify no frames. Make a second request, allow once, verify the visible on-device indicator and increasing frame count, then stop and verify frames cease. Run **Start Remote Support** with an attended RustDesk session, confirm both parties see the correct test endpoint and the disconnect closes the session. Mask employee details and all RustDesk connection information.

### M05 — Production-equivalent data, access and release evidence

1. Ask the release owner for the exact database engine and version plus the deployment topology and proxy trust configuration. Restore a sanitized representative database into an isolated staging deployment. Record the starting migration inventory and backup checksum. Run migration, integrity checks, the approved reverse-order rollback rehearsal and migration again. Verify data and required indexes. Restore the backup when rolling back a migration that intentionally removes stored feature data.
2. Use staging admins from two separate organizations and a non-admin account. Verify access to the authorized device, then rejection for the other organization's detail, command, screen and export routes. Verify an invalid or revoked QA token is rejected. Review proxy and Laravel logs with synthetic values to confirm that headers, enrollment tickets, passwords and secrets do not appear.
3. Record a go/no-go decision with the signed artifact digest, tested Git revision and approvals. Separate approval is required for any live deployment or destructive test. Phase 8 also remains approval-gated.

## Qualification result matrix

The baseline uses the same worktree as the prior correction report. This matrix lists fresh Phase 7 evidence. Where native, physical and live tests differ, the status applies to the environment in the row.

| ID | Feature and expectation | Phase 7 result | Status |
|---|---|---|---|
| QA01 | Laravel regression, including legacy Android and Windows enrollment, telemetry, activity, browser/download reports, authorization, command histories and consent | Initial run: 172 tests, 2,156 assertions ([Output](logs/QA01_laravel.txt)). Post-QA10 fix rerun: 173 tests, 2,159 assertions passed. | PASS, automated |
| QA02 | Build and execute Android tests and assemble release variant | 21 Android tests passed, 90 tasks executed, both build variants assembled. Release artifact uses a diagnostic placeholder URL. [Output](logs/QA02_android.txt) | PASS, build and unit only |
| QA03 | Windows installer fixture, credential recovery, screen handling and attended RustDesk IPC | All 13 standalone test files passed, including native DPAPI in the service-mode process, Windows setup, installer checks, and IPC. The wipe tests use stubs. [Output](logs/QA03_windows.txt) | PASS, automated Windows fixtures |
| QA04 | Fresh MySQL-compatible database migration, step rollback, reverse-order reset and reapply | All six migration steps exited 0 on isolated MariaDB 10.4.32. The final client metadata command had quoting trouble and did not serve as schema evidence. Exact deployment engine remains open. [Output](logs/QA04_mariadb.txt) | PASS, migration workflow only |
| QA05 | Authenticated native Android policy delivery, stale editing, kiosk state and rollback | Fresh debug APK reused the AOSP Device Owner. A stale edit returned 409. Laravel showed pending while the Agent was stopped. ActivityManager independently confirmed `LOCKED` before the dashboard showed enforcement. Remote exit and rollback received actual agent confirmation. [Output](logs/QA05_native.txt) | PASS, Android 14 emulator |
| QA06 | SQLite migration/rollback/reapplication, index and foreign keys | Single rollback and full reset/reapply passed. Final index and foreign-key integrity checks passed. [Output](logs/QA06_sqlite.txt) | PASS, isolated SQLite |
| QA09 | APK signature and identity | Build output for both variants has `com.company.deviceagent` version `1.0.7`, version code 8. Debug signature verification passed. The release artifact failed signature verification as expected for an unsigned APK. [Output](logs/QA09_artifacts.txt) | BLOCKED, authorized signed release |
| QA10 | First valid heartbeat after a recorded outage writes an online event | Initial probe failed ([Output](logs/QA10_liveness_probe.txt)). Fixed in `AuthenticateDeviceToken` and `DeviceEnrollmentController::heartbeat()`; verified by `test_heartbeat_records_online_transition_after_a_logged_outage` in `DeviceEnrollmentTest`. | PASS, fixed and verified |
| QA11 | Concurrent duplicate alert protection | Six independent workers targeted one outage. Checking the disposable DB found one active alert and one audit event. [Output](logs/QA11_alert_concurrency.txt) | PASS, concurrent SQLite |
| R01 | Fully Managed provisioning, APK download and physical Honor Pad 9 acceptance | Server QR/ticket, HTTPS check, role and tenant tests pass. Actual Honor QR, Setup Wizard and qualifying password acceptance require the signed artifact, target approval and tablet. | BLOCKED, physical and production |
| R02 | Android interactive screen viewing and remote support | Server-side acceptance/rejection/frame and RustDesk state/credential tests pass. MediaProjection and attended RustDesk on the physical tablet remain manual gates. | PASS automated, NOT TESTED physical |
| R03 | Windows telemetry, installation, liveness, attended RustDesk and live frames | Automated suite passes. A live approved employee endpoint and a separate viewer on staging are needed. | PASS automated, NOT TESTED live |
| R04 | Managed wipe and release-safe reporting | Automated default-disabled/expiry checks available. Managed pilot wipe rejected by design. Native result semantics require correction if included in release scope. | BLOCKED for rollout, NOT TESTED destructively |
| R05 | Cross-organization data, credential handling and CSV scaling | Existing tenant, role, device-token and CSV tests ran in QA01, including multi-chunk export and formula escaping. Live proxy and exact database-engine qualification remain open. | PASS automated, NOT TESTED live |

The initial QA10 probe failed because the shared device auth middleware wrote `last_seen_at` before the heartbeat computed `$wasOffline`. This has been resolved by capturing `device_was_offline` in `AuthenticateDeviceToken` before updating `last_seen_at` and checking both `$wasOffline` and a latest `offline` status log in `DeviceEnrollmentController::heartbeat()`, verified by `DeviceEnrollmentTest::test_heartbeat_records_online_transition_after_a_logged_outage`.

![Actual Laravel, Android and Windows regression output](screenshots/QA01-QA03_Regression_Suites.png)

![Actual migration run output on disposable MariaDB and SQLite](screenshots/QA04-QA06_Disposable_Database_Rollbacks.png)

![Actual unsigned release signature check and failing outage history assertion](screenshots/QA09-QA10_Artifact_Signature_And_Liveness_Probe.png)

![Local QA dashboard while Android confirmation is pending](screenshots/E03_Dashboard_Kiosk_Pending.png)

![Actual AOSP emulator under Android Lock Task](screenshots/E04_Emulator_Confirmed_Lock_Task.png)

![Local QA dashboard after Android confirms enforcement](screenshots/E04_Dashboard_Kiosk_Confirmed.png)

![Actual QA dashboard version history and completed rollback](screenshots/E06_Dashboard_Policy_History_And_Rollback.png)

Dashboard screenshots are redacted Chrome renderings of the genuine authenticated QA HTTPS responses. Terminal screenshots display actual recorded output. Emulator screenshots are direct screen captures.

## Focused access and safety checks

**QA12, PASS.** A fresh targeted TestDox run passed 38 tests and 533 assertions. It covers managed provisioning and ticket lifetime, scoped administration and credential isolation, policy version conflicts, managed app and wipe guards, Android screen consent, and attended support lifecycle. These are server-side/fixture tests. [Targeted results](logs/QA12_contracts.txt)

Selected source references for release issues. [Access middleware's liveness write](../../../app/Http/Middleware/AuthenticateDeviceToken.php#L54) · [Heartbeat transition check](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L393) · [Managed wipe guard](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L30) · [Android wipe status sequence](../../../android-agent/app/src/main/java/com/company/deviceagent/CommandHandler.kt#L139) · [Release build configuration](../../../android-agent/app/build.gradle.kts#L40).

### Database integrity follow-up

A second clean MariaDB run corrected the client quoting and finished the metadata assertions. It verified the command expiry index, the unique active-incident index and 63 foreign keys after the migration round trip. The acceptance environment still needs the confirmed production engine/version and a sanitized representative dataset. [Fresh MariaDB round trip and metadata](logs/QA04b_mariadb_metadata.txt)

![Actual concurrent alert and focused authorization test results](screenshots/QA11-QA12_Concurrent_Alerts_And_Security_Contracts.png)

![Actual native Android and dashboard kiosk policy round-trip output](screenshots/QA05_Android_Kiosk_Policy_Round_Trip.png)

## Native Android package, permission, and command follow-up

| ID | Result | Status |
|---|---|---|
| QA07 | Android 14 AOSP applied grant, deny and default on the fixture app. Android package state independently confirmed camera, microphone and fine location grants. Single-app and multi-app kiosk entered Lock Task and Android confirmed both remote exits. | PASS, emulator |
| QA07b | Approved APK install, suspension, resumption and uninstall all reached successful verified command state. The outer harness timed out polling HTTPS after the uninstall. Separate readback confirmed the recorded successful uninstall and independent Android package lookup confirmed absence. The original timeout remains in the raw log. | PASS for the evaluated operations, fixture polling timeout noted |
| QA08 | On the disposable Android emulator, a new remote lock command reached success, the backend stored the project lock, and the emulator displayed the locked state. The compound harness stopped during a SQLite polling error after issuing unlock. A separate readback confirmed successful unlock and unlatched project lock. Remote restart was also verified separately: Android boot count increased and the Agent confirmed the new boot to Laravel. | PASS for lock, supported unlock, and remote restart |

[Native workflow output](logs/QA07_apps_permissions.txt) · [Independent app and unlock readback](logs/QA07b_command_readback.txt) · [Android command output](logs/QA08_device_commands.txt) · [Remote restart verification](logs/QA08b_remote_restart.txt).

![Actual approved test app showing the emulator's granted permissions](screenshots/A12_Emulator_Runtime_Grants.png)

![Actual Android 14 multi-app kiosk launcher](screenshots/A14_Emulator_multi_Kiosk.png)

![Actual Android remote lock on the disposable emulator](screenshots/QA08_Android_Remote_Lock.png)

### Provisioning review checklist for the release owner

For the Google-certified Honor SKU, retain written eligibility or allowlist confirmation for the DPC package and signing certificate. Document it as an enterprise device-management package, including the role of enrollment authorization, clear disclosures, attended sharing and informed customer/user consent. Google explicitly excludes monitoring-only or eavesdropping solutions and installs lacking express informed consent from its approval scenarios. If the documented route is unavailable for this configuration, the QR release gate remains blocked. [Official custom DPC approval criteria](https://support.google.com/work/android/answer/16694822?hl=en)

![Actual app and lock readback, including the original QA polling timeout](screenshots/QA07-QA08_Native_App_And_Lock_Readback.png)

### QA13 Android security and password complexity

The emulator applied and read back seven native restrictions, including camera, screen capture, unknown sources, Bluetooth and Wi-Fi configuration, and app install/uninstall restrictions. Policy rollback cleared all seven. With a Medium password complexity policy, Android reported noncompliance with no screen-lock credential. After a temporary qualifying credential was set, a new policy attempt reported compliant with the observed Medium setting. **PASS on AOSP for enforcement and qualifying acceptance.** The physical Honor Pad 9 credential check remains pending. USB signaling by a compatible physical device was not exercised. [Native security and credential output](logs/QA13_security_password.txt)

QA13 also verified the off-policy rollback and removal of the temporary screen-lock credential from the disposable emulator after the test.

![Actual terminal evidence for native security controls and Medium credential acceptance](screenshots/QA13_Native_Security_And_Password_Complexity.png)

