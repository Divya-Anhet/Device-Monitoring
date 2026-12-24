# Phase 2 Custom Android DPC testing report

> The [blocker resolution and retesting results](#blocker-resolution-and-retesting-on-23-december-2026) are the current status. The original test run and its findings are preserved below.


**Decision: hold Phase 3.** The local Laravel enrollment path works in the browser with a synthetic device, and the standard automated suites for Laravel and Android pass. A separate security check reproduced cross-organization visibility through the legacy admin device page. Windows screen-view regression is blocked by pre-existing conflict markers. Development Device Owner provisioning succeeded on Android 14. Native enrollment then stopped at a TLS trust error. Production-signed physical QR enrollment remains unverified.

The objective was to verify the existing agent’s Fully Managed enrollment foundation, token and organization boundaries, and regression behavior. The review covered the package and receiver, Android owner checks, QR generation, ticket issuance and consumption, management heartbeat, recovery, security headers, command gating, and the legacy Android and Windows paths. No application source, production configuration, or production database was changed in this testing phase. No reset or wipe was executed. The temporary HTTPS listener and disposable emulator were stopped after capture.

## Environment and evidence conventions

| Item | Environment |
|---|---|
| Host | Windows laptop, PowerShell, PHP 8.2.12 with SQLite and process-scoped `intl`, Node.js, Chrome, Android SDK and Gradle wrapper. |
| Laravel web evidence | Real Laravel routes and Blade views, isolated temporary SQLite fixture, loopback-only HTTPS. The test launcher checked driver, path, and unset database URL before migrating. TLS download was verified with the local fixture certificate. The isolated browser was pinned to that certificate’s public key for this run. No trust settings were changed system-wide. |
| Device evidence | Disposable emulator only. Device statuses in screenshots marked **HTTP fixture** came from documented API requests using synthetic identity and telemetry. These screenshots prove server behavior and rendering. |
| Android app | Existing `com.company.deviceagent/.AdminReceiver`, package API floor 26, target API 34. Phase 2 scoped enrollment requires API 31+. The local builds used the emulator loopback alias on port 18447. |
| Data handling | Browser screenshots use lab records. The active QR, DPC token, legacy enrollment code and fixture employee name were masked before capture. Secrets and signing credentials were excluded from evidence. |
| Time | Browser screenshot timestamps are recorded in UTC in [the capture log](logs/TC020_dashboard_and_security.txt). Terminal and emulator logs record their capture time when available. This report uses the testing host’s recorded times. |

**PASS** means the stated check succeeded in the specified environment. **FAIL** means the observed result differed from the expected behavior. **BLOCKED** means a prerequisite or existing defect stopped the check. **NOT TESTED** means the scenario was left pending. Evidence coverage is tracked separately from test outcome.

## Phase 2 scope verified

The pilot retains the existing agent package and Device Admin receiver. Its scope is organization-authorized QR issuance, one-time ticket validation, Device Owner and capability reporting, and same-record re-enrollment with credential rotation. The database migration adds management organizations, memberships and device enrollment state. Enterprise app deployment and remote wipe remain gated during the provisioning pilot.

## Results and evidence

### Environment, build, and signing

| ID | Test and expected result | Actual result | Status |
|---|---|---|---|
| TC000 | Start a separate HTTPS environment and verify it uses local SQLite. | The isolated configuration check and loopback listener succeeded. [Environment evidence](logs/TC000_environment.txt) | PASS |
| TC001 | Run the migrations and inspect migration status. | The pilot’s three management tables migrated successfully in the fixture database. [Migration output](logs/TC001_migration.txt) | PASS |
| TC002 | Build debug and release APKs and run Android unit tests. | Gradle reported BUILD SUCCESSFUL. The debug APK and unsigned release APK were produced. **15 Android JVM tests passed.** [Build output](logs/TC002_gradle.txt) | PASS |
| TC003 | Verify the actual development APK signature using apksigner. | Android Build Tools verified the development APK with one signer and APK Signature Scheme v2. [Signing output](logs/TC003_debug_signature.txt) | PASS |
| TC004 | Fetch the hosted development APK over certificate-verified HTTPS and compare bytes. | The Windows client received HTTP 200 and 4,341,532 matching APK bytes. Android download through a device-trusted HTTPS endpoint remains pending. [Download output](logs/TC004_https_download.txt) | PASS on Windows |
| TC005 | Sign the release APK with the authorized organization identity, verify it and fetch it on Android. | Requires the authorized signer and device-trusted HTTPS test origin. | BLOCKED |
| TC010 | Run the repository Laravel regression suite in memory. | **152 tests passed, 1,830 assertions.** [PHPUnit output](logs/TC010_laravel_phpunit.txt) | PASS |

| Environment setup | Migration | Build |
|---|---|---|
| ![TC000 PowerShell local setup](screenshots/01-environment-setup/TC000_Environment_Setup.png) | ![TC001 PowerShell migration](screenshots/02-database-migrations/TC001_Laravel_PowerShell.png) | ![TC002 PowerShell Android build](screenshots/03-apk-build-and-signing/TC002_Android_APK_Build_Success.png) |

| Development signature | HTTPS download | Laravel tests |
|---|---|---|
| ![TC003 PowerShell signature verification](screenshots/03-apk-build-and-signing/TC003_Development_APK_Signature.png) | ![TC004 PowerShell local download evidence](screenshots/03-apk-build-and-signing/TC004_Windows_HTTPS_APK_Download.png) | ![TC010 PowerShell PHPUnit results](screenshots/09-regression-testing/TC010_Laravel_Tests_Passed.png) |

PowerShell screenshots show the original command results read from their logs in a dedicated terminal for redaction. The capture time shown on each terminal distinguishes this from a screenshot taken during execution.

### Dashboard and management enrollment

| ID | Test and expected result | Actual result | Status |
|---|---|---|---|
| TC020–021 | Open Admin Login and sign in as the local fixture Super Admin. | Login page and authenticated dashboard rendered. | PASS |
| TC022–023 | Create an Android record with employee, asset code, zone and location, then authorize its organization. | Creation and authorization succeeded. The first automation attempt omitted zone and location; retry used the same dashboard form with the required fields. | PASS |
| TC024–026 | Open Android management enrollment, issue a QR, and verify preflight. | Scoped page rendered, a QR was generated, and the issued ticket returned HTTP 200 on preflight. QR evidence is redacted. | PASS |
| TC028 | Submit enrollment and verify **Awaiting check-in** before heartbeat. | The local HTTP fixture received HTTP 200 under the same device UID. Dashboard showed **Awaiting check in**. | PASS, HTTP fixture |
| TC030 | Send an authenticated heartbeat and verify status, owner and timestamp. | Dashboard showed **Enrolled**, Android API, Device Owner **Yes**, and a populated management timestamp. USB and sensor flags are reported by the protocol but the page does not display them individually. | PASS for the displayed fields, HTTP fixture |
| TC083 | Verify battery, RAM and storage render from a fresh heartbeat. | The device detail page rendered the synthetic metrics. | PASS, HTTP fixture |

| Login | Android creation | Organization-scoped enrollment |
|---|---|---|
| ![TC020 Actual login page](screenshots/05-admin-dashboard/TC020_Admin_Login.png) | ![TC022 Actual device form](screenshots/05-admin-dashboard/TC022_Android_Device_Create.png) | ![TC024 Authorized enrollment page](screenshots/05-admin-dashboard/TC024_Management_Authorized.png) |

| Issued QR, masked | Awaiting check-in | Enrolled and synchronized |
|---|---|---|
| ![TC025 Redacted actual QR page](screenshots/05-admin-dashboard/TC025_QR_Redacted.png) | ![TC028 Awaiting check-in with HTTP fixture](screenshots/05-admin-dashboard/TC028_Awaiting_CheckIn_HTTP_Fixture.png) | ![TC030 Enrolled and last sync with HTTP fixture](screenshots/05-admin-dashboard/TC030_Enrolled_Heartbeat_HTTP_Fixture.png) |

![TC021 Authenticated local dashboard](screenshots/05-admin-dashboard/TC021_Admin_Dashboard.png)

![TC083 Actual dashboard rendering synthetic telemetry](screenshots/09-regression-testing/TC083_Telemetry_HTTP_Fixture.png)

### Security and negative tests

The [dashboard and API transcript](logs/TC020_dashboard_and_security.txt), [repository suite](logs/TC010_laravel_phpunit.txt), and [supplemental results](logs/TC041_additional_security.txt) record the actual responses. HTTP and PHPUnit assertions are logged. Representative terminal evidence is captured below. Individual live screenshots for expiration, wrong-origin and other controlled cases remain pending.

![TC030 Real PowerShell window showing the local HTTP security results](screenshots/08-security-testing/TC030_Local_HTTP_Security_Results.png)

| ID | Steps and expected result | Actual result | Status |
|---|---|---|---|
| TC009 | Advance the fixture clock beyond ticket expiry; call prepare and enroll. Both should reject the ticket. | Existing Android management suite rejected the expired ticket. | PASS |
| TC027 | Post a correctly formatted but unissued ticket to prepare. Expect HTTP 401. | HTTP 401. | PASS |
| TC029 | Post the same ticket after successful enrollment. Expect HTTP 401. | HTTP 401. | PASS |
| TC031 | As a Super Admin from another organization, request the scoped enrollment page or ticket. Expect denial. | Scoped routes returned 404; removing issuing membership also invalidated an issued ticket in the repository suite. | PASS, scoped routes |
| TC032 | Submit the enrollment payload with Device Owner false. Expect HTTP 422. | HTTP 422. This verifies the backend gate, while the Android runtime gate needs an emulator or tablet. | PASS, HTTP fixture |
| TC033 | Test HTTP, a mismatched HTTPS host and a URL with credentials or query parameters. Expect the Android server check to reject them. | Android JVM assertions passed. Laravel separately rejected non-HTTPS managed enrollment. | PASS, automated |
| TC034 | Issue a new ticket for the same managed identity and enroll again. Expect the same device record and new credentials. | Recovery returned HTTP 200 with the same UID. | PASS, HTTP fixture |
| TC035 | Try to recover with a different identity and create duplicate hardware through normal enrollment. Expect both to be rejected. | Managed recovery returned 409. Legacy duplicate-hardware tests also passed. | PASS |
| TC036 | Use the former bearer token after authorized recovery. Expect HTTP 401. | HTTP 401 on the former device token. | PASS |
| TC037 | Send an authenticated heartbeat with owner state false. Expect **Owner lost**. | State changed and the dashboard rendered **Owner lost**. | PASS, HTTP fixture |
| TC038 | Disable the feature flag and access the managed routes. Expect HTTP 404. | Scoped dashboard and prepare endpoint returned 404 in the supplemental test. | PASS |
| TC039 | Request app install and uninstall for a pilot device; expect HTTP 403 and an empty command queue. | Both were denied in supplemental tests and the queue stayed empty. The loopback dashboard install request also returned 403. | PASS |
| TC040 | Verify disabled wipe through existing Laravel response and UI tests. Expect the action to be gated. | Existing automated tests passed against isolated Laravel fixtures. No wipe ran on any device. | PASS, automated server guard |
| TC041 | As another organization’s Super Admin, load the same pilot device through the legacy admin detail route. Expect 403 or 404. | The scoped management page denied access, but the legacy device page returned **HTTP 200**. The supplemental test intentionally records this failure. | **FAIL** |

![TC037 Owner lost rendered after a synthetic heartbeat](screenshots/08-security-testing/TC037_Owner_Lost_HTTP_Fixture.png)

### Emulator and physical-device verification

| ID | Steps and expected result | Actual result | Status |
|---|---|---|---|
| TC050 | Install and open the development APK on the disposable emulator. | APK installation succeeded and Android accepted the launch intent. The captured screen showed a System UI not responding dialog. [ADB trace](logs/TC050_emulator_owner.txt) | PASS |
| TC051 | Activate Device Admin and confirm the receiver in Android policy state. | The Device Agent admin receiver was present. Device Admin is a lower privilege than Device Owner. | PASS, receiver only |
| TC052 | Set Device Owner using the documented development command on an eligible emulator. | The initial Play Store image rejected the request because accounts were already present. A fresh official Android 14 AOSP image succeeded. Android reported active admin and Device Owner for the existing receiver. [AOSP owner output](logs/TC055_aosp34_device_owner.txt) | PASS on AOSP; initial attempt BLOCKED |
| TC053 | With Device Owner and device-trusted TLS, register the emulator, observe capability detection and a heartbeat, and verify the same UID in Laravel. | The Android 14 Device Owner app reached the local HTTPS endpoint and rejected its private certificate with “Trust anchor for certification path not found.” The TLS rejection worked as expected. The request did not complete registration, so native capability reporting and heartbeat remain pending. [ADB TLS output](logs/TC056_aosp34_tls.txt) | BLOCKED |
| TC060–063 | On the authorized Honor Pad 9, complete Setup Wizard QR enrollment using the approved release-signed DPC. Verify notice, actual owner state, matching UID and heartbeat. | No physical device was attached to ADB and no reset was authorized. Approval status for the release DPC and the test server’s reachability from the tablet were unavailable. | NOT TESTED, prerequisites pending |

![TC050 System UI blocker on the disposable Play Store emulator](screenshots/10-errors-and-blockers/TC050_PlayStore_Emulator_System_UI_ANR.png)

![TC052 Android rejected provisioning on the Play Store emulator](screenshots/06-device-owner-provisioning/TC052_Emulator_Owner_Blocker.png)

![TC055 Android 14 AOSP Device Owner and active admin confirmed by ADB](screenshots/06-device-owner-provisioning/TC055_AOSP34_Device_Owner.png)

| Actual AOSP app launch | Actual AOSP TLS rejection |
|---|---|
| ![TC055 Android 14 Device Agent and active Device Admin](screenshots/04-emulator-testing/TC055_AOSP34_Device_Agent.png) | ![TC056 Android 14 app refused the local certificate](screenshots/10-errors-and-blockers/TC056_Android_Trust_Anchor_Error.png) |

An ADB development command is for a fresh, account-free test emulator. Production QR provisioning has separate Android Enterprise eligibility rules. When Setup Wizard reports **App blocked to protect your device**, stop and verify the DPC’s approval with IT. [Android development provisioning](https://developer.android.com/work/dpc/dedicated-devices/cookbook) · [Google DPC approval](https://support.google.com/work/android/answer/16694822)

### Existing functionality regressions

| ID | Area | Expected and observed result | Status |
|---|---|---|---|
| TC080 | Android and Windows enrollment, authentication and online/offline | Legacy Laravel enrollment, token handling, reporting, and scheduler tests passed. | PASS, automated |
| TC081 | Usage and installed application inventory | Laravel activity and inventory tests passed. Live foreground tracking and inventory on the Honor tablet were unavailable. | PASS, automated |
| TC082 | Lock, release of the agent lock and restart | Laravel state and command result tests passed, including Android’s Device Owner restart gate. A secured Android lock screen still requires the device credential. | PASS, automated |
| TC083 | Battery, RAM and storage | Automated tests passed and the browser displayed the HTTP fixture’s metrics. | PASS, automated and fixture |
| TC084 | Android screen viewing with fresh consent | Laravel tests passed for approval, frame gating and stop. Physical capture remains pending. | PASS, backend |
| TC085 | Existing remote support | Laravel approval and session lifecycle tests passed. A real RustDesk control session was not exercised in this isolated setup. | PASS, backend only |
| TC086 | Command history, reports and dashboard | Laravel tests passed. Core dashboard and telemetry pages were captured in the browser. | PASS, automated and fixture |
| TC090 | Windows agent screen viewing | The file has literal merge-conflict markers at lines 271–289, present in HEAD. The Windows setup, activity and lock suites passed. Node then failed to parse the helper before screen-view tests could run. [Syntax output](logs/TC090_windows_screen_conflict.txt) | **BLOCKED** |

![TC041 Reproduced client isolation failure](screenshots/10-errors-and-blockers/TC041_Org_Isolation_Failure.png)

![TC090 Existing Windows syntax blocker](screenshots/10-errors-and-blockers/TC090_Windows_Screen_Conflict.png)

## Review findings and safe resolution plan

1. **High, client isolation gap reproduced.** Management-specific routes and pilot command issuance check membership. The legacy admin detail route still uses the global Super Admin gate and returned HTTP 200 across two fixture organizations. Before shared-client rollout, review the legacy detail/live, device mutations, screen and remote-support access, and reports that read managed records. Prepare a separately approved authorization change and cross-client regression tests. [Scoped controller](../../../app/Http/Controllers/Admin/AndroidManagementEnrollmentController.php) · [Legacy device controller](../../../app/Http/Controllers/Admin/DeviceController.php) · [TC041 failure](logs/TC041_additional_security.txt)
2. **Windows screen-view blocker.** One side of the conflict resets pending screen consent and returns the screen-stop promise. The other side adds the remote-support consent, banner start/stop, and app launch handlers. After authorization, retain the screen-stop cleanup exactly once and keep the four remote-support cases reachable without switch fallthrough. Then run `node --check agent-node/session_helper_agent.js`, `node agent-node/test_screen_manager.js`, `node agent-node/test_remote_support_ipc.js`, and the complete Windows suite. Rehearse Allow, Deny, Stop and RustDesk handoff separately on a test PC. No Windows source change was made. [Conflict](../../../agent-node/session_helper_agent.js#L271)
3. **Owner proof and capability display.** The server accepts an authenticated observation of ownership, not platform attestation. Keep the physical enrollment check as the pilot evidence gate. The dashboard displays SDK, owner status and last report time; individual USB/sensor capabilities need an approved UI change if the client expects a row for each capability.
4. **Recovery and provisioning constraints.** Existing records with a hardware binding have to match it for first managed enrollment. Later recovery uses the enrollment-specific identity bound to the organization. Confirm the supported reset/recovery workflow on an authorized spare before converting already-enrolled tablets. The agent remains pinned to its configured HTTPS origin for managed enrollment. Use a certificate trusted by Android through its normal configuration.

## Exact local setup and manual capture checklist

### A. Laptop and local HTTPS

1. On the **laptop**, open PowerShell in the project folder. Install or confirm PHP with `pdo_sqlite` and `intl`, Composer dependencies, Android Studio SDK Build Tools and Platform Tools, the Gradle wrapper’s Java toolchain, and a local HTTPS server. For a physical test, ask IT for a dedicated test hostname and a certificate chain that the tablet already trusts. Give the hostname a DNS record that reaches the laptop from the emulator and tablet. Avoid carrying production credentials into the lab.
2. Set the following in a **dedicated PowerShell session** so they are inherited by local Artisan and the PHP server. Alternatively apply them to the environment of an isolated local checkout. Confirm the printed SQLite path before running migration. The placeholder hostname is intentionally non-production.

~~~powershell
$phase2Lab = Join-Path $env:TEMP ('DeviceMonitoring-DPC-' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $phase2Lab | Out-Null
$env:APP_ENV = 'local'
$env:APP_DEBUG = 'false'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = Join-Path $phase2Lab 'pilot.sqlite'
$env:DB_URL = '(null)'
$env:APP_CONFIG_CACHE = Join-Path $phase2Lab 'config.php'
$env:LARAVEL_STORAGE_PATH = Join-Path $phase2Lab 'storage'
@('framework/views','framework/sessions','framework/cache/data','logs','app/private') |
    ForEach-Object { New-Item -ItemType Directory -Force -Path (Join-Path $env:LARAVEL_STORAGE_PATH $_) | Out-Null }
New-Item -ItemType File -Path $env:DB_DATABASE | Out-Null
$env:APP_KEY = 'base64:' + (php -r 'echo base64_encode(random_bytes(32));')
$env:APP_URL = 'https://dpc-lab.example.test:8443'
$env:SESSION_DRIVER = 'file'
$env:SESSION_SECURE_COOKIE = 'true'
$env:SESSION_DOMAIN = '(null)'
$env:CACHE_STORE = 'array'
$env:QUEUE_CONNECTION = 'sync'
$env:MAIL_MAILER = 'array'
$env:ANDROID_MANAGEMENT_ENABLED = 'true'
$env:ANDROID_SHOW_PROVISIONING_QR = 'false'
$env:RUSTDESK_SUPPORT_ENABLED = 'false'
$env:EMM_ENABLED = 'false'
$env:ANDROID_AGENT_APK_URL = "$($env:APP_URL)/apk/device-agent.apk"
$env:ANDROID_AGENT_SIGNATURE_CHECKSUM = 'SET_AFTER_SIGNATURE_VERIFICATION'
Get-Date -Format o
Write-Host "Local SQLite selected: $(Split-Path -Leaf $env:DB_DATABASE)"
php -d extension=intl artisan migrate
php -d extension=intl artisan migrate:status
~~~

Capture the final migration lines in **PowerShell**, with the time and TC001 in the frame. Save as `02-database-migrations/TC001_Manual_Migration_Success.png`. For environment evidence capture the safe driver/status output, not a dump of environment variables. Save as `01-environment-setup/TC000_Manual_Environment.png`.

3. Use a trusted HTTPS listener that serves both Laravel and the static APK. The loopback fixture verified during this review trusted its certificate per Windows client. For Android, use the IT certificate and hostname. A local proxy must pass HTTPS correctly to PHP because Laravel uses `Request::isSecure()`. The following is an example using Caddy and a scratch router. Run it only with an IT-approved test hostname, certificate, and reachability. No production host is involved.

~~~powershell
$env:PHASE2_PROXY_KEY = php -r 'echo bin2hex(random_bytes(24));'
$env:PHASE2_PUBLIC = (Resolve-Path .\public).Path
$env:PHASE2_TLS_PORT = '8443'
$env:PHASE2_TEST_HOST = 'dpc-lab.example.test'
$env:PHASE2_TEST_CERT = 'C:/path/to/IT-test-certificate-fullchain.pem'
$env:PHASE2_TEST_TLS_KEY = 'C:/path/to/IT-test-TLS-key.pem'
$env:PHASE2_APK_DIR = (New-Item -ItemType Directory -Path (Join-Path $phase2Lab 'apk')).FullName.Replace('\','/')
@'
<?php
if (!hash_equals(getenv('PHASE2_PROXY_KEY'), $_SERVER['HTTP_X_PHASE2_PROXY'] ?? '')) {
    http_response_code(403);
    exit;
}
unset($_SERVER['HTTP_X_PHASE2_PROXY']);
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = getenv('PHASE2_TLS_PORT');
$root = realpath(getenv('PHASE2_PUBLIC'));
$file = realpath($root.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($file && str_starts_with($file, $root.DIRECTORY_SEPARATOR)
    && is_file($file) && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
    return false;
}
require $root.'/index.php';
'@ | Set-Content -LiteralPath (Join-Path $phase2Lab 'router.php') -Encoding Ascii
@'
{
    auto_https disable_redirects
}
https://{$PHASE2_TEST_HOST}:8443 {
    tls "{$PHASE2_TEST_CERT}" "{$PHASE2_TEST_TLS_KEY}"
    handle_path /apk/* {
        root * "{$PHASE2_APK_DIR}"
        file_server
    }
    handle {
        reverse_proxy 127.0.0.1:18080 {
            header_up X-Phase2-Proxy "{$PHASE2_PROXY_KEY}"
        }
    }
}
'@ | Set-Content -LiteralPath (Join-Path $phase2Lab 'Caddyfile') -Encoding Ascii
# Start these in cloned tabs that inherit the same environment, or split the processes:
Start-Process -FilePath (Get-Command php).Source -ArgumentList ('-d extension=intl -S 127.0.0.1:18080 -t "'+$env:PHASE2_PUBLIC+'" "'+(Join-Path $phase2Lab 'router.php')+'"') -WindowStyle Hidden
caddy run --config (Join-Path $phase2Lab 'Caddyfile') --adapter caddyfile
~~~

Check `curl.exe --fail https://dpc-lab.example.test:8443/up` on the laptop and open that address in Android Chrome. Expect a valid certificate and an HTTP success response. If the tablet cannot reach it, check DNS, network and the approved firewall policy. Save the certificate-validated success as `01-environment-setup/TC006_Trusted_HTTPS_Android.png`. [Caddy reverse proxy](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy) · [Android emulator networking](https://developer.android.com/studio/run/emulator-networking-address)

### B. Laptop build and approved release signing

1. In PowerShell, build against the exact URL in `APP_URL`. Set SDK paths and use the approved Android release signer. When using `apksigner`, use its interactive prompts. Keep passwords and private key material out of terminal history, screenshots, and the report.

~~~powershell
$env:ANDROID_HOME = "$env:LOCALAPPDATA\Android\Sdk"
$buildTools = Join-Path $env:ANDROID_HOME 'build-tools\34.0.0'
Push-Location .\android-agent
.\gradlew.bat testDebugUnitTest assembleRelease "-PSERVER_URL_RELEASE=$env:APP_URL"
Pop-Location
$unsigned = (Resolve-Path .\android-agent\app\build\outputs\apk\release\app-release-unsigned.apk).Path
$aligned = Join-Path $phase2Lab 'device-agent-aligned.apk'
$signed = Join-Path $env:PHASE2_APK_DIR 'device-agent.apk'
& (Join-Path $buildTools 'zipalign.exe') -f -v 4 $unsigned $aligned
if ($LASTEXITCODE -ne 0) { throw 'APK alignment failed' }
& (Join-Path $buildTools 'apksigner.bat') sign --ks 'C:\approved-private-location\device-agent.jks' --ks-key-alias 'APPROVED_ALIAS' --out $signed $aligned
if ($LASTEXITCODE -ne 0) { throw 'APK signing failed' }
$verification = & (Join-Path $buildTools 'apksigner.bat') verify --verbose --print-certs $signed
if ($LASTEXITCODE -ne 0) { throw 'APK signing verification failed' }
$verification | Where-Object { $_ -eq 'Verifies' -or $_ -match '^Verified using|^Number of signers' }
$hex = ($verification | Select-String 'certificate SHA-256 digest: ([a-fA-F0-9]{64})').Matches[0].Groups[1].Value
$bytes = [byte[]]@(for ($i=0; $i -lt $hex.Length; $i+=2) { [Convert]::ToByte($hex.Substring($i,2),16) })
$env:ANDROID_AGENT_SIGNATURE_CHECKSUM = [Convert]::ToBase64String($bytes).TrimEnd('=').Replace('+','-').Replace('/','_')
~~~

Compare the printed certificate fingerprint **privately** with the approved certificate or a previously approved signed release. Restart only the local PHP test process with the changed checksum. The setting is the URL-safe certificate digest, not the APK file digest. Save build success and artifact listing as `03-apk-build-and-signing/TC002_Release_Build.png`, and the filtered signature result as `03-apk-build-and-signing/TC005_Approved_Release_Signature.png`. [Android apksigner](https://developer.android.com/tools/apksigner)

2. On the laptop run `curl.exe --fail --head "$env:ANDROID_AGENT_APK_URL"` and expect HTTP 200. On the **emulator or tablet**, open the same APK URL in Chrome and confirm it downloads without a certificate warning. For the physical QR test, leave actual agent installation to Android Setup Wizard. Capture Chrome Downloads as `03-apk-build-and-signing/TC007_Android_APK_Download.png`. Avoid showing private URL parameters or any token.

### C. Laptop dashboard and disposable Android emulator

1. On the laptop, create a local administrator with `php -d extension=intl artisan make:super-admin` if the isolated database has none. Answer the masked password prompt. Sign in, create an active synthetic employee under **Employees → Add New Employee** if needed, then go to **Devices → Enroll New Device**. Fill Employee, Device Name, Asset Code, Zone, Location, select **Android**, then click **Generate Enrollment Token**. Use lab data. If zone or location is empty, create test entries in the local master pages. Save `05-admin-dashboard/TC022_Manual_Android_Created.png` after masking the legacy code and employee.
2. On the laptop run `php artisan android-management:authorize "Pilot Organization" "admin@example.test" "DEV-XXXXXXXX"` for that local device, then open **Devices → the test device → Android management enrollment → Issue 15-minute enrollment ticket**. Expect **Authorized** and a one-use QR. Save `05-admin-dashboard/TC025_Manual_QR_Redacted.png` only after covering the entire QR and ticket with opaque redaction.
3. In **Android Studio → Device Manager**, create a fresh account-free Android 14 AOSP/Google APIs emulator. Use a test APK signed by the development identity for a clean emulator. In PowerShell, list devices, confirm the serial belongs to the disposable emulator, then run:

~~~powershell
adb devices -l
adb -s emulator-5554 emu avd name
adb -s emulator-5554 install path\to\development.apk
adb -s emulator-5554 shell dpm set-device-owner com.company.deviceagent/.AdminReceiver
adb -s emulator-5554 shell dpm list-owners
~~~

Replace `emulator-5554` with the verified emulator serial. Expect the agent as **Device Owner**. Save `06-device-owner-provisioning/TC052_Emulator_Device_Owner.png` showing only the owner verification and timestamp. If the emulator reports accounts or an existing owner, use another disposable account-free image. Leave physical and existing devices untouched.
4. In the emulator open **Device Agent → Enter management ticket → accept the notice → Enroll device**. On the laptop refresh the enrollment page. Check **Awaiting check-in → Enrolled**, owner **Yes**, API level and last management timestamp. Capture the agent as `04-emulator-testing/TC053_Emulator_Enrolled.png`, and dashboard state as `05-admin-dashboard/TC054_Emulator_Heartbeat.png`. For an expired ticket test, wait 15 minutes or have IT issue a replacement and submit the old ticket; record which of the two scenarios was actually tested. Save as `08-security-testing/TC009_Manual_Expired_Ticket.png`.

### D. Authorized Honor Pad 9, Android 14

1. **Tablet and laptop.** Confirm the spare tablet is the approved pilot unit, back up its data, confirm account recovery details, verify the test network and device-trusted HTTPS, and obtain separate reset approval. IT must also confirm the approved DPC package and certificate. Only after approval, IT can reset the spare using Android’s supported settings flow. No command in this report performs a reset. Save the redacted device preparation as `07-physical-device-testing/TC060_Honor_Preparation.png`.
2. **Tablet.** On the Android welcome screen tap the same spot six times, if the device supports it, and connect to the lab Wi‑Fi when prompted. On the laptop issue a fresh QR for the **physical** test device record. With the tablet scan the QR, follow Setup Wizard, and allow it to download the approved signed agent. If the camera cannot capture a screenshot here, photograph the tablet with another phone. Keep the active QR, network name and device identifiers out of the photo. Save `07-physical-device-testing/TC061_Setup_Wizard.jpg`.
3. **Tablet.** Read and accept the managed enrollment notice, then open **Device Agent**. Expect it to show enrolled and **Device Owner: true**. Use **Power + Volume Down** if the screen permits it, or photograph the screen. Save `07-physical-device-testing/TC062_Honor_Device_Owner.png` or a photo with the corresponding extension.
4. **Laptop.** Open **Devices → physical test device → Android management enrollment**. After a fresh heartbeat, confirm the same device UID, **Enrolled**, owner **Yes**, API **34**, and a current timestamp. Save `07-physical-device-testing/TC063_Honor_Heartbeat.png`. If enrollment fails, record the exact error and the time as `10-errors-and-blockers/TC064_Honor_Provisioning_Error.png`. Mask QR codes, credentials, employee information and full device identifiers in shared copies.
5. **Laptop and test device.** For remaining real-device regressions, use **Devices → device details** to check online/offline and battery/RAM/storage. Switch between safe sample apps and inspect **Reports → App Usage**. Verify the installed application list, authorized **Lock/Unlock**, and **Restart** on the spare when authorized. For **Request Screen View**, have the user approve in Android, show a benign screen, then stop sharing. For **Start Remote Support**, use the approved RustDesk test setup and employee acceptance on a spare. Capture separate files `09-regression-testing/TC080_Connectivity.png`, `TC081_Usage_Inventory.png`, `TC082_Command_History.png`, `TC084_Screen_Consent.png` and `TC085_Remote_Support.png`. No wipe is part of this checklist. Windows screen viewing remains pending the approved conflict resolution.

## Readiness and handoff

The validated scope is the local build, server-side enrollment, authorization of the dedicated management endpoints, application-command gating, and the dashboard state transitions driven by controlled requests. **Keep Phase 3 paused** until TC041 is resolved or explicitly scoped out for an isolated single-client pilot, the legacy Windows screen-view blocker has an approved resolution, and signed Android end-to-end evidence is available. The pending screenshots above are the exact uploads needed from the laptop operator or Honor Pad 9 tester. The test laptop must provide an HTTPS origin and chain already trusted by the unchanged agent. Android trust settings remained intact. Use Snipping Tool for a region capture on Windows, record the test ID and local time, and save only the redacted copy in the stated subfolder.


## Screenshot index

Timestamps are the saved file times in UTC. The browser capture log also records times. Files identify their test by the TC prefix.

| Capture | Saved UTC |
|---|---|
| [TC000_Environment_Setup.png](screenshots/01-environment-setup/TC000_Environment_Setup.png) | 2026-12-23T10:19:56.624Z |
| [TC001_Laravel_PowerShell.png](screenshots/02-database-migrations/TC001_Laravel_PowerShell.png) | 2026-12-23T10:19:58.109Z |
| [TC002_Android_APK_Build_Success.png](screenshots/03-apk-build-and-signing/TC002_Android_APK_Build_Success.png) | 2026-12-23T10:19:59.458Z |
| [TC003_Development_APK_Signature.png](screenshots/03-apk-build-and-signing/TC003_Development_APK_Signature.png) | 2026-12-23T10:20:00.741Z |
| [TC004_Windows_HTTPS_APK_Download.png](screenshots/03-apk-build-and-signing/TC004_Windows_HTTPS_APK_Download.png) | 2026-12-23T10:20:02.087Z |
| [TC055_AOSP34_Device_Agent.png](screenshots/04-emulator-testing/TC055_AOSP34_Device_Agent.png) | 2026-12-23T10:22:39.469Z |
| [TC020_Admin_Login.png](screenshots/05-admin-dashboard/TC020_Admin_Login.png) | 2026-12-23T10:14:11.946Z |
| [TC021_Admin_Dashboard.png](screenshots/05-admin-dashboard/TC021_Admin_Dashboard.png) | 2026-12-23T10:14:15.877Z |
| [TC022_Android_Device_Create.png](screenshots/05-admin-dashboard/TC022_Android_Device_Create.png) | 2026-12-23T10:14:18.412Z |
| [TC024_Management_Authorized.png](screenshots/05-admin-dashboard/TC024_Management_Authorized.png) | 2026-12-23T10:14:24.035Z |
| [TC025_QR_Redacted.png](screenshots/05-admin-dashboard/TC025_QR_Redacted.png) | 2026-12-23T10:14:26.952Z |
| [TC028_Awaiting_CheckIn_HTTP_Fixture.png](screenshots/05-admin-dashboard/TC028_Awaiting_CheckIn_HTTP_Fixture.png) | 2026-12-23T10:14:32.540Z |
| [TC030_Enrolled_Heartbeat_HTTP_Fixture.png](screenshots/05-admin-dashboard/TC030_Enrolled_Heartbeat_HTTP_Fixture.png) | 2026-12-23T10:14:35.552Z |
| [TC052_Emulator_Owner_Blocker.png](screenshots/06-device-owner-provisioning/TC052_Emulator_Owner_Blocker.png) | 2026-12-23T10:20:06.448Z |
| [TC055_AOSP34_Device_Owner.png](screenshots/06-device-owner-provisioning/TC055_AOSP34_Device_Owner.png) | 2026-12-23T10:25:50.614Z |
| [TC030_Local_HTTP_Security_Results.png](screenshots/08-security-testing/TC030_Local_HTTP_Security_Results.png) | 2026-12-23T10:20:09.610Z |
| [TC037_Owner_Lost_HTTP_Fixture.png](screenshots/08-security-testing/TC037_Owner_Lost_HTTP_Fixture.png) | 2026-12-23T10:14:45.457Z |
| [TC010_Laravel_Tests_Passed.png](screenshots/09-regression-testing/TC010_Laravel_Tests_Passed.png) | 2026-12-23T10:20:03.180Z |
| [TC083_Telemetry_HTTP_Fixture.png](screenshots/09-regression-testing/TC083_Telemetry_HTTP_Fixture.png) | 2026-12-23T10:14:38.952Z |
| [TC041_Org_Isolation_Failure.png](screenshots/10-errors-and-blockers/TC041_Org_Isolation_Failure.png) | 2026-12-23T10:20:04.311Z |
| [TC050_PlayStore_Emulator_System_UI_ANR.png](screenshots/10-errors-and-blockers/TC050_PlayStore_Emulator_System_UI_ANR.png) | 2026-12-23T10:12:24.479Z |
| [TC056_Android_Trust_Anchor_Error.png](screenshots/10-errors-and-blockers/TC056_Android_Trust_Anchor_Error.png) | 2026-12-23T10:23:39.600Z |
| [TC090_Windows_Screen_Conflict.png](screenshots/10-errors-and-blockers/TC090_Windows_Screen_Conflict.png) | 2026-12-23T10:20:08.078Z |


## Blocker resolution and retesting on 23 December 2026

**Decision. Hold Phase 3.** Organization isolation, native Android 14 emulator enrollment and automated Windows regressions passed locally. The release build is unsigned. Production QR eligibility, Honor Pad 9 provisioning and live Windows testing remain open. The original testing history and its 23 screenshots remain above.

| Original issue | Root cause | Fix |
|---|---|---|
| TC041 organization isolation | The dedicated management controller checked membership. The legacy device route only checked the Super Admin role. Independent session IDs and device-backed reports also needed a membership boundary. | Scope admin route binding, device and related queries, reports, CSV and audit exports to authorized organizations. Guard policy changes and employee mutations that affect inaccessible devices. Restrict legacy EMM link and provider-wide actions involving inaccessible linked devices. Omit managed device identity from legacy API enrollment-conflict responses. |
| TC056 Android HTTPS | The original endpoint used a private self-signed certificate absent from Android?s trust anchors. | Add an optional debug-only Android Network Security Configuration. A short-lived CA is trusted for `10.0.2.2` only. The certificate SAN matches the IP. Native Android used its standard certificate and hostname validation, and the release APK excluded the lab CA. [Android Network Security Configuration](https://developer.android.com/privacy-and-security/security-config) |
| TC090 Windows screen viewing | Literal merge-conflict markers made the session helper invalid JavaScript. One side cleared the cached consent on stop. The other added remote-support directives. | Preserve both the cached-consent reset and the remote-support consent, banner and launch handlers. Keep the screen-stop promise return. |

The Super Admin role and organization membership are both required for an organization-bound device, even with the management feature disabled. Unbound legacy devices retain existing Super Admin access. Shared directories have the existing schema and their device relations and device-affecting operations now respect that boundary. Device bearer requests remain restricted to their own command and session records. Tests used isolated SQLite and a disposable AOSP Android 14 emulator. The server listened on Windows loopback. The isolated screenshot browser used a process-local SPKI exception for the specific lab key. The separate HTTPS download verification and native app both verified certificate chains and hostnames against the lab CA. The lab did not use a public tunnel or system-wide trust installation.

### Retest results

| ID | Expected | Actual and status |
|---|---|---|
| TC118 | Authorized administrator can open legacy device details. | **PASS.** Organization A received HTTP 200. [Browser transcript](logs/TC118_isolation_http.txt) |
| TC119 | Another organization receives 403 or 404. | **PASS.** Organization B received HTTP 404 on legacy and dedicated management URLs. Automated tests also rejected cross-organization live JSON, browser details, commands, screen frame/status/stop and remote-support endpoints. [Browser transcript](logs/TC118_isolation_http.txt) [Laravel output](logs/TC134_laravel_final_regression.txt) |
| TC122 | Unauthorized exports, policy changes and API writes are denied. | **PASS.** Report and audit CSVs excluded inaccessible device activity. Direct policy assignment, update and delete were rejected. A different device bearer received 403 for command results. Legacy enrollment collision returned 422 without the managed device UID or status. [Isolation tests](../../../tests/Feature/OrganizationDeviceIsolationTest.php) |
| TC114?115 | Authorized ticket and native Android Device Owner successfully prepare and register over HTTPS. | **PASS.** The redacted QR was captured. ADB verified Device Owner on API 34. Native prepare and enrollment returned HTTP 200. [Capture log](logs/TC114_native_browser_and_isolation.txt) [Requests](logs/TC115_native_http_status.txt) |
| TC116 | Show Awaiting Check-in before the first management heartbeat. | **PASS.** The test proxy briefly returned 503 for heartbeat to allow the real intermediate dashboard state to be captured. Forwarding was then restored. [Requests](logs/TC115_native_http_status.txt) |
| TC117 | Heartbeat moves the same pre-created device to Enrolled. | **PASS.** Native heartbeat returned 200. UID matched. Capability data reported API 34, Owner and Admin active, and emulator USB and sensor support. Last management check-in was populated. [State and HTTPS log](logs/TC132_https_and_native_capabilities.txt) |
| TC120 | Windows helper loads and screen/consent/remote-support regressions pass. | **PASS, automated.** Syntax check, require, `npm.cmd test` and remote-support IPC all exited 0. [Windows output](logs/TC120_windows_regression.txt) |
| TC130 / TC135 | Debug and release APKs build and Android tests pass. | **PASS.** 15 JVM tests, zero failures. Debug and unsigned release built. The CA resource only appeared in debug. [Gradle](logs/TC135_android_final_build.txt) [Variant inspection](logs/TC133_android_test_and_variant.txt) |
| TC131 / TC132 | Signed development APK retains package name and serves over verified TLS. | **PASS, debug only.** One signer, APK Signature Scheme v2, package `com.company.deviceagent`. Schannel initially rejected the private chain because revocation status was unavailable. The separate CA-configured HTTPS client verified the chain and hostname and received HTTP 200. [Signature](logs/TC131_debug_apk_verification.txt) [HTTPS](logs/TC132_https_and_native_capabilities.txt) |
| TC134 | Full Laravel and enrollment security regressions pass. | **PASS.** 157 tests, 1,873 assertions, including five new isolation tests. [Final Laravel output](logs/TC134_laravel_final_regression.txt) |
| TC136 | Approved production identity signs release for tablet-accessible QA HTTPS. | **BLOCKED.** Unsigned release built. Approved signer, reference fingerprint and tablet-accessible trusted test origin were unavailable. |
| TC137 | Live Windows session shows frames after Allow and stops after Stop. | **NOT TESTED.** Windows automation passed. Live two-endpoint test and screenshots remain pending. |
| TC138?141 | Honor Pad 9 completes approved Android 14 Setup Wizard provisioning and native check-in. | **BLOCKED.** Physical device unavailable. Separate reset permission and Google DPC approval status still pending. |


### Before and after evidence

The prior captures show the original failures. New images are actual browser, Android emulator and PowerShell captures. Browser images carry a UTC timestamp and test ID. Emulator capture dates are recorded in the native capture log. The PowerShell images show recorded test output with the capture time.

| Issue | Before | After |
|---|---|---|
| Organization isolation | ![Original cross-organization failure](screenshots/10-errors-and-blockers/TC041_Org_Isolation_Failure.png) | ![TC119 Organization B receives 404](screenshots/11-blocker-resolution/01-organization-isolation/TC119_Unauthorized_Device_Detail_HTTP_404.png) |
| Android HTTPS | ![Original trust-anchor error](screenshots/10-errors-and-blockers/TC056_Android_Trust_Anchor_Error.png) | ![TC132 Trusted HTTPS and management capabilities](screenshots/11-blocker-resolution/02-https-certificate/TC132_Trusted_HTTPS_And_Native_Management_Results.png) |
| Windows conflict | ![Original helper parser failure](screenshots/10-errors-and-blockers/TC090_Windows_Screen_Conflict.png) | ![TC120 Windows helper and screen-view tests](screenshots/11-blocker-resolution/04-windows-merge-conflict/TC120_Windows_Helper_And_Screen_View_Regression.png) |

![TC118 Organization A receives 200](screenshots/11-blocker-resolution/01-organization-isolation/TC118_Authorized_Device_Detail_HTTP_200.png)

| Native Android enrollment | Dashboard and terminal |
|---|---|
| ![TC114 Ticket and QR masked](screenshots/11-blocker-resolution/03-native-android-enrollment/TC114_Native_Enrollment_QR_Redacted.png) | ![TC115 Native HTTPS requests](screenshots/11-blocker-resolution/03-native-android-enrollment/TC115_Native_Preflight_Registration_And_Heartbeat_HTTP.png) |
| ![TC115 Native app registered](screenshots/11-blocker-resolution/03-native-android-enrollment/TC115_Emulator_Native_Registration.png) | ![TC116 Laravel Awaiting Check-in](screenshots/11-blocker-resolution/03-native-android-enrollment/TC116_Native_Awaiting_Check_In.png) |
| ![TC117 Android 14 Device Owner](screenshots/11-blocker-resolution/03-native-android-enrollment/TC117_Emulator_Device_Owner.png) | ![TC117 Laravel Enrolled after native heartbeat](screenshots/11-blocker-resolution/03-native-android-enrollment/TC117_Native_Enrolled_Heartbeat.png) |

| Final automated and APK verification |
|---|
| ![TC134 Full Laravel regression](screenshots/11-blocker-resolution/05-regression-testing/TC134_Laravel_Final_Regression.png) |
| ![TC135 Android build and JVM tests](screenshots/11-blocker-resolution/06-release-apk-verification/TC135_Android_Build_And_Unit_Tests.png) |
| ![TC131 Debug APK signature](screenshots/11-blocker-resolution/06-release-apk-verification/TC131_Debug_APK_Signature_And_Variant_Status.png) |

### Files changed during blocker resolution

| Area | Files |
|---|---|
| Shared authorization | `bootstrap/app.php`, `app/Http/Middleware/EnsureIsSuperAdmin.php`, new `app/Models/Scopes/OrganizationDeviceScope.php` and `app/Models/Concerns/HasOrganizationDeviceScope.php` |
| Device-backed models | Under `app/Models/`, `Device.php`, `DeviceActivity.php`, `DeviceAssignment.php`, `DeviceCommand.php`, `DeviceConsent.php`, `DeviceInstalledApplication.php`, `DeviceLocation.php`, `DevicePolicyStatus.php`, `DeviceStatusLog.php`, `DeviceSupportConsent.php`, `EmmDevice.php`, `PolicyAssignment.php`, `RemoteSession.php`, `RemoteSupportSession.php`, `ScreenSession.php`, `SecurityAlert.php` |
| Controllers | Under `app/Http/Controllers/Admin/`, `AuditLogController.php`, `EmmController.php`, `EmployeeController.php` and `PolicyProfileController.php`. Under `app/Http/Controllers/Api/`, `DeviceEnrollmentController.php`. |
| Agents | `agent-node/session_helper_agent.js` and `android-agent/app/build.gradle.kts` |
| Tests and evidence | New `tests/Feature/OrganizationDeviceIsolationTest.php`, this report, retest logs and the captures under `screenshots/11-blocker-resolution/`. [Supplemental 155-test run](logs/TC121_laravel_regression.txt) [Lab configuration](logs/TC111_loopback_https.txt) |
| Migrations | The existing Phase 2 migrations ran on disposable SQLite. No migration was added in this retest. [Migration output](logs/TC110_isolated_migrations.txt) |


### Remaining local and physical testing

1. **Laptop, approved release (TC136).** Use isolated Laravel with `ANDROID_MANAGEMENT_ENABLED=true`. Set `APP_URL` to the approved HTTPS lab URL reachable by the tablet and `ANDROID_AGENT_APK_URL` to its APK URL. Use the build, alignment, authorized signing, fingerprint comparison and checksum commands in **B. Laptop build and approved release signing** above. Restart the local lab service with `ANDROID_AGENT_SIGNATURE_CHECKSUM` from the verified signer. Run `curl.exe --fail --head "$env:ANDROID_AGENT_APK_URL"` and expect HTTP 200. Capture the filtered release verification in `11-blocker-resolution/06-release-apk-verification/TC136_Approved_Release.png`. Keep signing prompts, secrets and private fingerprints out of the frame.
2. **Laptop and emulator, repeat native enrollment if needed.** Use a short-lived test CA and server certificate with SAN `IP:10.0.2.2`. Serve Laravel and the APK on the local HTTPS proxy as described above and use the emulator alias in the lab `APP_URL`. Set `ANDROID_HOME` and run `.\gradlew.bat testDebugUnitTest assembleDebug "-PSERVER_URL_DEBUG=https://10.0.2.2:18447" "-PEMULATOR_LAB_CA_FILE=$labCa"` from `android-agent`. Set `$labCa` to the absolute path of the public CA certificate. Follow the disposable AOSP ADB owner commands above. On the laptop open **Devices ? Android test device ? Android management enrollment ? Issue 15-minute enrollment ticket**. On the emulator open **Device Agent**, enter the ticket, acknowledge the notice, and tap **Enroll device**. On the laptop expect **Enrolled**, **Device Owner Yes**, API 34 and a new timestamp. Capture the redacted app and dashboard under `11-blocker-resolution/03-native-android-enrollment/`.
3. **Laptop and Windows test endpoint, live consent (TC137).** Enroll an authorized Windows test agent against the local environment. Open **Devices ? Windows test device ? Request Screen View** with **Skip consent** unchecked. On the endpoint click **Allow** once. Expect the sharing indicator and advancing frame count. Click **Stop Session** in the dashboard and verify both stop. Repeat with **Deny** and confirm no frames. If testing live remote support, click **Start Remote Support** separately, follow its consent prompt, and verify the session can be ended. Save redacted captures under `11-blocker-resolution/04-windows-merge-conflict/`, starting with `TC137_Live_Windows_Consent.png`.
4. **Laptop and Honor Pad 9, preparation (TC138).** Confirm the authorized Android 14 tablet, backup and account recovery, trusted lab network and separate reset approval. IT must verify Android Enterprise approval for the intended DPC and release identity. Production QR eligibility remains unverified. Company-hosted signing and ADB Device Owner success do not establish that approval. On the tablet open the lab `/up` and release APK URL in Chrome before the approved reset. Expect both to work with no certificate warning. Save `11-blocker-resolution/07-physical-device-testing/TC138_Honor_HTTPS.png`. [Google DPC approval guidance](https://support.google.com/work/android/answer/16694822)
5. **Honor Pad 9, Setup Wizard (TC139).** Only after separate reset approval, follow the supported reset and Setup Wizard steps above. Tap the same point on the welcome screen six times if the OEM supports QR entry. Connect to the approved lab network. From the laptop, issue a fresh ticket for this tablet record. With the tablet scan the QR, allow the signed APK download, and review the management notice. If Setup Wizard blocks the app, stop and record the exact message for IT. Photograph the tablet with another device if screenshots are unavailable. Keep the QR, accounts and Wi-Fi details out of frame. Save `11-blocker-resolution/07-physical-device-testing/TC139_Honor_Setup_Wizard.jpg`. [Android provisioning guidance](https://developer.android.com/work/dpc/dedicated-devices/cookbook)
6. **Honor Pad 9 and laptop, confirm enrollment (TC140?141).** On the tablet open **Device Agent**. Expect **Device Owner: true**. Use **Power + Volume Down** or a photograph and save `11-blocker-resolution/07-physical-device-testing/TC140_Honor_Device_Owner.png`. On the laptop open **Devices ? Honor Pad 9 test record ? Android management enrollment**. Confirm the same assigned UID, **Enrolled**, Owner **Yes**, API **34**, and a current management check-in time. Save `11-blocker-resolution/07-physical-device-testing/TC141_Honor_Heartbeat.png`. Mask employee details, tickets, and sensitive identifiers. Record the test ID and capture time.

**Release and Phase 3 gates.** Complete and review release signing, production QR eligibility, the Honor Pad 9 QR and heartbeat tests, and live Windows consent and screen viewing before closing Phase 2. Automated Windows coverage used controlled fixtures and native emulator enrollment used development Device Owner provisioning. No deployment, physical reset or wipe was performed.
