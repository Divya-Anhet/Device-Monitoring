# Windows regression test results

Baseline `Yash-dm` at `e620883f`, inspected with the existing GAP-15 working tree. No application fixes were made, so there is one current regression baseline. Test outcomes here are distinct from native acceptance outcomes.

| Suite | Result | Scope |
|---|---|---|
| Laravel PHPUnit 11.5.58, PHP 8.2.12 | 206 tests, 2,729 assertions passed. Zero failures, errors or skips reported. | Unit/feature, SQLite in memory, including API, authorization, command/report, screen consent, support, website and extension flows |
| Windows Agent Node | 14 scripts passed, zero failed scripts. Node scripts provide assertions and process exit codes individually. | Six in `npm test`, plus eight supplemental scripts with mocked side effects |
| PowerShell parse | 14 scripts, zero parse failures | Syntax only. Windows policy and installer actions were excluded. |
| JavaScript syntax | 44 files, zero syntax failures | Agent and Chrome extension |
| Vite frontend | 63 modules transformed, build passed | Assets in a temporary directory and served to isolated Chromium |
| C# service compilation | Passed through phase 1 and phase 2 fixture scripts | Local .NET Framework compiler with fixture pipes. SCM registration and service execution excluded. |
| Signed Windows installer | Not run | No ISCC found at standard locations or on PATH. Signed release identity and native test environment pending. |
| Native Windows E2E, Windows/edition matrix and soak | Not run | No authorized dedicated VM/device. No disruptive test on the working machine. |
| MariaDB/production dependencies | Not run | Local evidence uses SQLite. No production access was used. |

## Commands and fixture scope

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='sqlite'
$env:DB_DATABASE=':memory:'
$env:DB_URL=''
$sdk=Join-Path $env:LOCALAPPDATA 'Android/Sdk/build-tools/35.0.0'
$env:DM_TEST_APK_FIXTURE=(Resolve-Path 'dist/Android-MDM-QA-Kiosk-1-v1.apk').Path
$env:DM_TEST_AAPT=Join-Path $sdk 'aapt.exe'
$env:DM_TEST_APKSIGNER=Join-Path $sdk 'lib/apksigner.jar'
php -d extension=intl vendor/bin/phpunit --do-not-cache-result
npm.cmd run build -- --outDir $auditTemporaryBuildDir
```

From `agent-node`, `npm.cmd test` ran setup server, activity resilience, lock manager, screen manager, single instance and 401 reset. Supplemental runs used `node <script>` with `test_401_service_runtime.js`, `test_phase1_secrets_service.js`, `test_phase2_ipc_helper.js`, `test_phase3_migration_uninstall.js`, `test_policy_manager.js`, `test_remote_support_ipc.js`, `test_website_policy.js` and `test_wipe_and_app_deploy.js`.

PowerShell used `System.Management.Automation.Language.Parser.ParseFile` on `agent-node` scripts. JavaScript files used `node --check`. Existing test scripts drove temporary files, callback doubles, IPC simulations or loopback HTTP. Website registry, restart, wipe, install and uninstall execution used simulated paths. The phase 3 migration test restricted its operations to private temporary fixture paths and used `-SkipSystemSideEffects`. No production API credentials or physical devices were used.

### Regression correspondence

- Device provisioning, session role/auth, enrollment replay and telemetry use [DeviceEnrollmentTest](../../../tests/Feature/DeviceEnrollmentTest.php), [Phase3FeaturesTest](../../../tests/Feature/Phase3FeaturesTest.php) and the Chromium fixture.
- Screen viewing uses [ScreenViewingTest](../../../tests/Feature/ScreenViewingTest.php). Legacy and invitation support have [RemoteSessionTest](../../../tests/Feature/RemoteSessionTest.php) and [RemoteSupportTest](../../../tests/Feature/RemoteSupportTest.php).
- Website scope and browser ingestion use [WebsiteManagementTest](../../../tests/Feature/WebsiteManagementTest.php) and [DeviceBrowserActivityTest](../../../tests/Feature/DeviceBrowserActivityTest.php). Installed application enforcement requires OS confirmation.
- Legacy profile, managed app command execution, secret handling and service fallback rely on Agent fixture tests and the source traces in the [inventory](WINDOWS_COMPLETE_FEATURE_INVENTORY.md).

## Chromium and API fixture evidence

The final run reported **25 screenshot cases passed, 0 failed**, with one combined API/CSV assertion group also passing. The fixture ran Chrome via DevTools on an isolated temporary profile, fresh file SQLite, loopback HTTPS and locally built Vite assets. The browser used regular login/form CSRF and the device routes used the disposable device token. The API assertions checked one-time Windows enrollment and replay rejection, authenticated heartbeat and inventory, foreground activity intake and the CSV row. The two initial page-heading assertions were corrected against the actual templates, then rerun successfully. The local self-signed test certificate applied to the loopback Chromium profile. This harness provides no evidence for Windows Agent TLS production acceptance.

The following images are actual Chromium captures. Page render cases verify visible content and navigation. The data-bearing cases independently checked the synthetic data described below. Native Windows enforcement, interactive dialogs, actual devices and unexecuted states have no screenshots in this audit.

| Screenshot | What it shows |
|---|---|
| [01-device-pending.png](screenshots/01-device-pending.png) | Provisioned fixture before enrollment |
| [02-device-live.png](screenshots/02-device-live.png) | Enrolled fixture after heartbeat and telemetry |
| [03-app-inventory.png](screenshots/03-app-inventory.png) | Fixture app reported by authenticated inventory API |
| [04-dashboard.png](screenshots/04-dashboard.png) | Dashboard with Windows fixture |
| [05-devices-filter.png](screenshots/05-devices-filter.png) | Windows-filtered device list |
| [06-app-usage.png](screenshots/06-app-usage.png) | Application usage with submitted QA activity |
| [07-device-activity.png](screenshots/07-device-activity.png) | Device activity with the same submitted QA activity |
| [08-employee-activity.png](screenshots/08-employee-activity.png) | Employee-wise report render |
| [09-screen-time.png](screenshots/09-screen-time.png) | Active foreground time report render |
| [10-online-history.png](screenshots/10-online-history.png) | Online/offline report render |
| [11-login-logout.png](screenshots/11-login-logout.png) | Login/logout report render |
| [12-command-history.png](screenshots/12-command-history.png) | Command history render |
| [13-screen-sessions.png](screenshots/13-screen-sessions.png) | Screen session report render |
| [14-remote-sessions.png](screenshots/14-remote-sessions.png) | Remote sessions report render |
| [15-consents.png](screenshots/15-consents.png) | Consent report render |
| [16-tamper-alerts.png](screenshots/16-tamper-alerts.png) | Tamper report render |
| [17-audit.png](screenshots/17-audit.png) | Audit log page |
| [18-app-catalog.png](screenshots/18-app-catalog.png) | Managed installer catalog page |
| [19-policies.png](screenshots/19-policies.png) | Legacy profile page |
| [20-website-management.png](screenshots/20-website-management.png) | Website Management page |
| [21-browser-activity.png](screenshots/21-browser-activity.png) | Browser activity page |
| [22-provision.png](screenshots/22-provision.png) | Windows enrollment form |
| [23-employees.png](screenshots/23-employees.png) | Employee directory |
| [24-zones.png](screenshots/24-zones.png) | Zones page |
| [25-locations.png](screenshots/25-locations.png) | Locations page |

### Synthetic command lifecycle

An additional Chromium run submitted an unsupported command (HTTP 422), queued a restart for the synthetic fixture, verified that duplicate submission yielded one heartbeat dispatch, blocked an anonymous result (401), submitted a simulated terminal failure (200), and rejected a terminal replay (422). Chromium independently checked the failure text in command history and its completion event in the audit log. The fixture had no connected Windows Agent. No restart was invoked.

- [Command History with the synthetic failure](screenshots/26-command-fixture-result.png)
- [Filtered Audit Logs with the same synthetic completion](screenshots/27-command-fixture-audit.png)

The temporary Chromium script ran as `node "$env:TEMP\dm-windows-complete-browser.cjs"` with `DM_BROWSER_BUILT_ASSETS` pointing to the temporary Vite output. The command lifecycle pass used the same script with `DM_WIN_COMMAND_FIXTURE=1`. It exercised the regular app routes on loopback. The ordinary browser run produced 25 proof images and the command pass added two.
