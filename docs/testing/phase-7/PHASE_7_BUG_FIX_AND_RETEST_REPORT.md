# Phase 7 bug fixes and retesting

Physical-device and live acceptance remain **NOT TESTED** for BUG-01 through BUG-04. Local qualification passed. The authorized Android release signature is **BLOCKED** pending the release signer. The project remains **NO-GO** for production acceptance of these four corrections until the staged rollout is approved and the live checks below pass.

## Investigation and correction

| ID | Reported behavior and root cause | Local result |
|---|---|---|
| BUG-01 | Windows telemetry remained current while WhatsApp stayed on screen. The installed service records telemetry independently. The helper emits a closed interval for the previous app when focus changes, and Laravel used its latest historical row as live foreground without an age check. The installed helper reproduced this with synthetic Notepad and Calculator input. | The helper and portable tracker supply live observations separately from usage history. Laravel timestamps them on receipt and clears the dashboard on lock, missing or stale observation, or offline status. Automated **PASS**. |
| BUG-02 | The same close-only reporting delayed usage updates. Separately, Windows durations and the report could count stored durations beyond the selected dates or across overlapping legacy records. Reports used the device's current assignment for historical rows and the missing-duration calculation used the timestamps in reverse order. | The service helper checkpoints a stable window every minute, closes intervals on focus changes, and uses the same boundary for adjacent intervals. Laravel derives Windows interval duration from timestamps, clips overlapping intervals and report boundaries, excludes unclosed intervals, and uses the assignment at interval start when history exists. Legacy devices without assignment history use their existing employee association. Android keeps its event and duration semantics. Automated **PASS**. |
| BUG-03 | Installed Windows binaries on the local laptop differed from the checkout. The installed screen manager returns boolean Allow. The installed helper forwards it as a boolean and its IPC validator rejects it with `Invalid decision: true`. The old helper starts its local stream and banner after the pipe write while Laravel still awaits the decision, and it can ask again on the next requested heartbeat. The current checkout also lost requester and timeout fields through IPC and could discard a cached response on an intervening stop. | The service relays the explicit per-session decision, repeats it without opening another dialog, and uses Laravel's request fields. Capture waits for the server's active state and requires prior approval. The helper waits for an actual HTTP frame result, and it cancels stale prompts and stops on termination, lock or server rejection. Laravel accepts a same-decision retry without a second audit entry and rejects expired approval. IPC and server flow **PASS**. Live frames remain unverified. |
| BUG-04 | The dashboard used the legacy Android command route. A standing consent record let it skip the dialog and issue an immediate active banner. The alternative tried to open an activity from the background. The legacy API treated receiving RustDesk credentials as a connected session. Direct RustDesk success is consistent with a failure in this dashboard integration. The deployed Android APK version and runtime logs were unavailable, so the exact live branch of the old handler is unconfirmed. | Both Android entry points open the existing attended page. The device receives a per-session notification and tapping **Review request** opens **Approve request** and **Deny**. Laravel records approval, handoff and any independently verified RustDesk connection separately. The legacy Android start/callback route is rejected, and the Android Agent clears the old banner. The Windows legacy command path remains in use. Routing, approval, denial, expiry and handoff fixtures **PASS**. Physical notification and RustDesk data-plane behavior remain unverified. |

Reviewed local Git history including the prior screen-view fix `98f7e86a`, the activity/RustDesk merge `07722008`, and the recent merge `7a90429e`. The comparison with the installed Windows package was a local read. The first helper probe attempted to initialize its default queue and Windows denied the write. The repeat stubbed the queue and reproduced the same result without touching installed data. No service restart or installation was performed. Android's notification-tap workflow follows [Android's official activity security guidance](https://developer.android.com/guide/components/activities/secure-bal).

## Verification

| Test | Expected and observed result | Status |
|---|---|---|
| Laravel full, isolated SQLite | Activity, screen-session, RustDesk, authorization and Custom DPC regressions pass. 176 tests, 2,201 assertions. | PASS |
| Laravel focused | Six regressions cover Windows foreground, Windows overlap/date/employee attribution, screen approval through stored frames and stop, Android invitation and handoff, Android denial/expiry, and Windows denial/expiry. 131 assertions. | PASS |
| Disposable MariaDB 10.4.32 | Usage date/overlap and historical employee fixture plus system process filtering and process name normalization. Three tests, 31 assertions. Actual live database version remains unconfirmed. | PASS |
| Windows Agent | All 13 test files passed, including activity resilience, session helper IPC, screen consent and frame relay, attended RustDesk IPC, installer fixture and credential recovery. No installed service replacement. | PASS |
| Android | 21 unit tests, debug APK and unsigned release APK including release lint. First combined run hit a release lint failure on JDK 25. The release build passed using JDK 17 for Gradle. | PASS |
| Signed Android update and physical Windows/Android testing | Authorized signer and consent-based physical and live acceptance pending. No connected device or emulator was reported by ADB during qualification. | BLOCKED signing, NOT TESTED physical/live |

[Windows local output](logs/bug-fixes/windows.txt) · [Laravel](logs/bug-fixes/laravel.txt) · [Focused cases](logs/bug-fixes/focused-laravel.txt) · [MariaDB](logs/bug-fixes/mariadb.txt) · [Android build and unit tests](logs/bug-fixes/android.txt) · [Android release](logs/bug-fixes/android-release.txt)

![Local before-fix Windows activity fixture](screenshots/bug-fixes/BUG01_BUG02_Installed_Helper_Reproduction.png)

![Installed and updated Windows IPC behavior](screenshots/bug-fixes/BUG03_Installed_And_Updated_IPC.png)

![Focused local tests and MariaDB results](screenshots/bug-fixes/BUG01_BUG02_BUG03_BUG04_Focused_Test_Results.png)

![Complete local test suite output](screenshots/bug-fixes/PHASE7_Bugfix_Regression_Suites.png)

The screenshots are browser captures of actual recorded local test output. Live UI and physical device screenshots remain pending.


## Changed files and rollout requirements

- Windows runtime for BUG-01 through BUG-03 includes [agent.js](../../../agent-node/agent.js), [ipc_bridge.js](../../../agent-node/ipc_bridge.js), [session_helper_agent.js](../../../agent-node/session_helper_agent.js), [screen_manager.js](../../../agent-node/screen_manager.js), and [window_tracker.js](../../../agent-node/window_tracker.js). Windows fixtures changed in [test_activity_resilience.js](../../../agent-node/test_activity_resilience.js) and [test_screen_manager.js](../../../agent-node/test_screen_manager.js).
- Laravel for BUG-01 and BUG-02 includes [DeviceController.php](../../../app/Http/Controllers/Admin/DeviceController.php), [DeviceEnrollmentController.php](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php), [ReportController.php](../../../app/Http/Controllers/Admin/ReportController.php), [DeviceActivity.php](../../../app/Models/DeviceActivity.php), and the [usage view](../../../resources/views/admin/reports/app-usage.blade.php). BUG-03 changes [DeviceScreenSessionController.php](../../../app/Http/Controllers/Api/DeviceScreenSessionController.php).
- BUG-04 changes [RemoteSessionController.php](../../../app/Http/Controllers/Admin/RemoteSessionController.php), the device [inventory](../../../resources/views/admin/devices/index.blade.php), [detail](../../../resources/views/admin/devices/show.blade.php), and [attended support](../../../resources/views/admin/devices/remote-support.blade.php) views. The Agent changes are [AgentService.kt](../../../android-agent/app/src/main/java/com/company/deviceagent/AgentService.kt), [CommandHandler.kt](../../../android-agent/app/src/main/java/com/company/deviceagent/CommandHandler.kt), and [RemoteSupportActivity.kt](../../../android-agent/app/src/main/java/com/company/deviceagent/RemoteSupportActivity.kt).
- Laravel tests changed in [Phase3FeaturesTest.php](../../../tests/Feature/Phase3FeaturesTest.php), [ScreenViewingTest.php](../../../tests/Feature/ScreenViewingTest.php), [RemoteSessionTest.php](../../../tests/Feature/RemoteSessionTest.php), and [RemoteSupportTest.php](../../../tests/Feature/RemoteSupportTest.php).

| Bug | Laravel rollout after approval | QA device upgrade | Database |
|---|---|---|---|
| BUG-01 | Yes, new optional Windows heartbeat observation and dashboard behavior | Update Windows service JavaScript and helper together. Older agents show no recent foreground observation until upgraded. | No new migration |
| BUG-02 | Yes, usage report and ingest correction | Update Windows Agent for periodic checkpoints. Report-side corrections also apply to existing closed records. | No new migration |
| BUG-03 | Yes, expiry and idempotent server acknowledgements | Update Windows service JavaScript and helper together. The local installed version has the incompatible IPC payload. | No new migration |
| BUG-04 | Yes, attended route, existing support feature flag and setup | Use the APK signed by the authorized release owner for an in-place Android upgrade. | No new migration. Verify the existing attended-support migrations have run. |

### Artifacts

- Windows [package](../../../dist/device-agent-20261228-1449.zip) targets the live HTTPS endpoint. This is the project's portable source ZIP, which excludes Node dependencies and a compiled installer. Use it as the JavaScript payload on the same installed runtime or build the usual internal installer.
- Android [debug APK](../../../dist/DeviceAgent-1.0.7-phase7-bugfixes-live-debug.apk) is for disposable QA only. The SDK verified its debug signature. The [unsigned release APK](../../../dist/DeviceAgent-1.0.7-phase7-bugfixes-live-release-unsigned.apk) passed release build and lint, and contains the live HTTPS URL. Both use `com.company.deviceagent`, version name 1.0.7, version code 8. The authorized signing identity must be verified separately. See the [Windows build log](logs/bug-fixes/windows-build.txt), [Android debug metadata](logs/bug-fixes/android-artifact.txt), and [release digest](logs/bug-fixes/android-release.txt).

![APK and Windows package verification output](screenshots/bug-fixes/BUG04_APK_And_Windows_Build_Verification.png)

![Android unsigned release build and metadata](screenshots/bug-fixes/BUG04_Unsigned_Release_Build_And_Metadata.png)

## Live QA handoff after rollout approval

### Windows QA update

Have IT use its normal installer pipeline when available. For a matching existing service installation, an authorized IT administrator can apply the verified QA package as a JavaScript update. Close open screen and support sessions first. In elevated PowerShell on the QA endpoint, verify the installed service and directory.

```powershell
sc.exe qc DeviceMonitoringAgent
Get-Service DeviceMonitoringAgent
$install = Join-Path $env:ProgramFiles 'DeviceAgent'
$package = 'C:\QA\device-agent-20261228-1449.zip'
$stage = Join-Path $env:TEMP ('phase7-agent-' + [guid]::NewGuid())
$backup = Join-Path $env:TEMP ('phase7-agent-backup-' + [guid]::NewGuid())
$files = 'agent.js','ipc_bridge.js','session_helper_agent.js','screen_manager.js','window_tracker.js'
Expand-Archive -LiteralPath $package -DestinationPath $stage
New-Item -ItemType Directory -Path $backup | Out-Null
foreach ($file in $files) {
    Get-Item -LiteralPath (Join-Path $stage $file),(Join-Path $install $file) -ErrorAction Stop | Out-Null
    Copy-Item -LiteralPath (Join-Path $install $file) -Destination $backup -ErrorAction Stop
}
Stop-Service DeviceMonitoringAgent -ErrorAction Stop
foreach ($file in $files) {
    Copy-Item -LiteralPath (Join-Path $stage $file) -Destination $install -Force -ErrorAction Stop
}
Start-Service DeviceMonitoringAgent -ErrorAction Stop
Get-Service DeviceMonitoringAgent
```

Use the directory reported by `sc.exe qc` if the service is installed elsewhere. This update copies only the listed files. Keep the backup for rollback. Confirm the same UID reconnects before sending test commands. If the service fails to start, have IT restore all five backed-up files as a set while the QA service is stopped, then restart it and record the failure.

### Android QA update

Have the release owner align and sign the unsigned APK using the existing approved release-signing pipeline. On their workstation, run `apksigner verify --verbose --print-certs <approved-current.apk>` and the same command on the new signed APK. Compare the signer certificate SHA-256 digests before an in-place update. Use the company deployment process or authorized ADB and `adb install -r <new-signed.apk>`. A signature mismatch is a stop condition. Keep the app installed and retain the existing UID and enrollment.

Have the team lead check the effective attended-support setting `RUSTDESK_SUPPORT_ENABLED`, the existing support migrations, device assignment, the registered RustDesk ID, and the employee support notice. Preserve the organization's approved RustDesk configuration and click confirmation. With no configured provider audit API, the dashboard will report handoff and RustDesk remains the source of connection and disconnect evidence.


## Manual acceptance order

Use one authorized QA endpoint at a time. Start with BUG-01 and record the result before moving on. Save screenshots in `docs/testing/phase-7/screenshots/bug-fixes/`. Include the test ID, timestamp, QA device UID and the shown result. Mask employee information, window contents, credentials, tokens and RustDesk IDs. Do not include real employee sessions.

1. **BUG-01, Windows current application.** From a separate admin browser, open **Devices → Windows QA device → Current Activity**. On the QA endpoint, open Notepad and leave an empty document in focus. Allow up to 20 seconds on the normal five-second heartbeat. Check that the current application, window title and start time change. Switch the endpoint to Calculator and check again. Lock the QA Windows session from its keyboard, check that **No recent foreground activity** appears with telemetry still updating, then unlock normally. Capture `BUG01_Live_Notepad.png`, `BUG01_Live_Calculator.png` and `BUG01_Live_Locked.png`. If telemetry works but the app does not appear, verify that the updated helper files were installed together and ask IT to check that the log records a session-helper connection. **NOT TESTED.**
2. **BUG-02, Windows application usage.** On the same QA endpoint focus Notepad for roughly 20 seconds, then Calculator for roughly 20 seconds, then switch to a third application so both intervals close. Wait for activity upload. In the admin portal open **Reports → App Usage Report**, filter to the QA device, correct QA employee and today's dashboard date. Compare new duration or delta with the stopwatch for both apps and export CSV using the same filters. Expect the individual app time to match within polling tolerance and the two durations to represent separate intervals. Capture `BUG02_Live_Usage_Filter.png` and `BUG02_Live_CSV.png`. Existing activity outside the test can affect totals, so record a baseline first. Close the test apps. **NOT TESTED.**
3. **BUG-03, Windows consent and frames.** From the admin browser open the QA device detail and leave **Skip consent** unchecked. Click **Request Screen View**. First click **Deny** on the endpoint and confirm denied and zero frames. Start another request, click **Allow** once, and confirm that the same session becomes active, the banner appears, and frames increment as an empty window moves. Click **Stop Session** and confirm the banner disappears and frames cease. Run a separate request and let it expire without responding. Capture `BUG03_Live_Denied.png`, `BUG03_Live_Active_Frame_Count.png`, and `BUG03_Live_Stopped.png`. If stuck, record session ID and the sanitized Windows agent and Laravel response errors for that ID. **NOT TESTED.**
4. **BUG-04, Android attended support.** On an authorized Android QA device open Device Agent and enable its notifications through Android Settings. Accept the **Remote support notice** if shown. Open RustDesk and make sure your organization uses attended click confirmation. From the laptop open **Devices → Android QA device → Start Remote Support**, enter the device's RustDesk ID if missing, select **Save device ID**, then **Start Remote Support** on the attended page. On Android tap **Remote support requested → Review request**. Deny one request, refresh the dashboard and verify that launch is unavailable. Start another, approve on the device, then on the dashboard choose **Refresh status → Continue to RustDesk → Open RustDesk**. Have the employee accept the incoming request in RustDesk. Verify a harmless interaction on a non-sensitive screen, disconnect in RustDesk, then select **Close dashboard request**. Let another request expire without action and verify a stale notification cannot approve it. Capture `BUG04_Live_Review_Prompt.png`, `BUG04_Live_Approved_Handoff.png`, `BUG04_Live_RustDesk_Connection.png` and `BUG04_Live_Closed.png`. If the notification fails to appear, verify notifications and channel settings, readiness, the assignment and the enrolled APK version. **NOT TESTED.**

Existing Custom DPC authorization, Honor Pad 9 provisioning, signed APK acceptance, and other pending Phase 7 qualification items remain tracked in the release qualification report. No phase progression, deployment, production database changes, device reset, wipe or consent bypass was performed.
