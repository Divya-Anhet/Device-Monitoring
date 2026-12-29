# Website Management implementation and testing

## Release decision

**Production readiness is pending.** This change provides organization-scoped policy administration, a restricted Android Work Browser mode, and a Windows agent implementation for Chrome and Edge registry policy. Enforcement is scoped to supported browser navigation. The feature requires a trusted QA endpoint and an isolated Windows browser acceptance run before rollout.

## Implementation

Baseline: branch `Yash-dm` at `ef55401b` with a clean working tree at the start of implementation. The feature changes and evidence are local.

- **Dashboard.** Open **Website Management**, choose your organization, and create or publish a policy. The policy editor supports unrestricted, allowlist and blocklist modes, enabling and disabling, and restoring a previous version as a new version. Concurrent edits against an outdated version return HTTP 409. Assignments, observed reports and CSV downloads are scoped to organization members with the existing Super Admin role.
- **Assignments.** Explicitly enroll a QA device in Website Management before it can receive an assignment. For a device currently without organization ownership, this action associates its existing record with the selected organization. Verify its ownership with the organization administrator first. The assignment order is device, group, platform. Disabled assignments fall through to the next applicable enabled policy. Use an explicit unrestricted policy when a device must make an exception to a restrictive group or platform policy. Groups reuse existing Android policy group records and use independent Website Management membership, so assigning a Windows device to a website group does not change its Android-policy state.
- **Rules.** Enter one HTTPS rule per line. `https://portal.example.test` matches the exact hostname. `https://*.example.test` matches the named domain and its subdomains. A port is optional. An Android literal path such as `https://portal.example.test/login` matches only that path. The syntax does not accept URL credentials, query rules, fragments, percent-encoded rule paths or dot segments. Use reviewed ASCII DNS names and explicit approved authentication hosts. Windows returns Unsupported for a restrictive policy containing a literal-path rule because the enterprise format uses path prefixes.
- **Android.** Standard Monitoring and Fully Managed devices use the same Work Browser scope. The last accepted policy is retained in the agent's existing encrypted preferences. Restricted mode uses a native HTTPS GET client that evaluates the destination before each request and each HTTP redirect. Pages render as text and safe, explicitly handled links. Unrestricted mode uses the existing WebView and download and reporting flows. Restricted pages cannot run forms, JavaScript, popups, scripts, external intents, embedded resources or download handling. Interactive authentication and login-dependent work sites require additional work and acceptance testing. Existing DPC browser suspension, app installation restrictions and kiosk settings are independently managed and must be separately configured and verified. Website assignment does not activate kiosk or manage other browsers.
- **Windows.** The agent uses the documented Chrome and Edge URL policies, with a wildcard block and approved exceptions in allowlist mode. It checks machine and loaded-user registry configuration and the existing Device Monitoring legacy profile before taking ownership. It records the values written in the service data directory, confirms readback and restores only matching agent-owned values. Interrupted or unexplained registry changes surface as a conflict. A browser can still receive effective cloud, MDM or Group Policy settings outside these inspected keys. Confirm source and status in each browser's policy view. Windows reports registry application only. It does not provide visit or block events, application control, service-level traffic filtering or guarantees for individual dynamic page interactions.
- **Compliance.** Pending means the current revision has not been acknowledged. Applied, Failed, Unsupported and Conflict are agent reports. Stale means the last acknowledgement is older than ten minutes. Android consent-gated observations report only hostnames and decisions from the restricted browser, subject to the existing browser reporting authorization. No form content, passwords, query strings or cookies are in the website access event payload. Events awaiting transmission are held in a bounded in-memory buffer. Windows reports no fabricated observations.
- **Offline policy.** An unsuccessful sync preserves the preceding accepted policy. Publishing an unrestricted version or removing the last applicable assignment sends an explicit unrestricted snapshot. Lower revisions do not replace a newer local state. Make sure all affected endpoints acknowledge a rollback before decommissioning the backend or agents.

## Database and routes

The additive migration `2026_12_29_000001_create_website_management.php` creates `website_policy_revisions`, `website_policies`, `website_policy_versions`, `website_managed_devices`, `website_policy_assignments` and `website_access_events`. Organization, device and policy relationships use foreign keys. Assignment targets are validated under the organization lock. Existing organization memberships and administrative audit logs are reused.

| Method | Endpoint | Request and response |
|---|---|---|
| GET | `/admin/website-management?organization={uuid}` | Organization dashboard, policies, current assignments, device status and recent observations. Optional `decision=allowed\|blocked`. |
| POST | `/admin/website-management/{organization}/publish` | CSRF, `policy_id` optional, current `version`, `name`, `enabled`, `mode`, newline-delimited `rules`, and optional `restore` version. Redirects on success, 409 on stale edit. |
| POST | `/admin/website-management/{organization}/devices` | CSRF, existing `device_id`, optional existing organization `group_id`. Redirects on success. |
| POST | `/admin/website-management/{organization}/assignments` | CSRF, `kind=device\|group\|platform`, `target`, nullable `policy_id`. Null removes the assignment. |
| GET | `/admin/website-management/{organization}/compliance.csv` | Streams device compliance. Optional `platform=android\|windows`. |
| GET | `/admin/website-management/{organization}/access.csv` | Streams observed Android access events. Optional `decision=allowed\|blocked`. |
| POST | `/api/v1/devices/website-policy/sync` | HTTPS with an existing device bearer token. Optional current `revision`, `status`, `scope`, safe `reason` code and batch of up to 50 Android events. Observations require the current reporting key header and employee assignment. Returns nullable `website_policy` and accepted event IDs. Each policy contains organization, revision, policy ID/name/version, mode and normalized rules. Unbound agents receive null. |

Unauthorized organizations receive 404. Invalid or revoked device credentials are rejected by the existing token middleware. Production deployment must preserve trusted HTTPS proxy settings and redact the reporting key header alongside existing credentials.

## Fresh verification and artifacts

| Check | Result | Evidence |
|---|---|---|
| Laravel full regression suite | PASS | `190 tests, 2459 assertions` on isolated in-memory SQLite. An initial enrollment ticket lifetime assertion failed under a slower run and passed on subsequent runs. The suite also caught an acknowledgement column error during development. The final full run passed after correction. |
| Laravel migration round trip | PASS | Fresh migration, Website Management migration rollback and re-migration passed on disposable SQLite. Production database engine rehearsal is pending. |
| Android JVM unit tests and debug build | PASS | `24 tests, 0 failures, 0 errors`. `:app:assembleDebug` succeeded. |
| Windows regression suite and package | PASS | 13 existing test scripts and two new Node test cases passed. Existing IPC, consent and RustDesk fixtures ran. Windows policy writes were exercised with an injected registry adapter. |
| Windows browser detection and registry inspection | PASS | A read-only check detected supported versions of both installed browsers and read their policy registry locations. |
| Android native Work Browser (WA-AND-01 and WA-AND-02) | PASS | On a new Android 14 AOSP emulator, Work Browser displayed the restriction for `example.org` and opened the approved HTTPS text page at `example.com`. The instrumentation seeded a synthetic policy through the agent's encrypted store. No live or staging policy delivery was exercised on the emulator. |
| Android cache restart (WA-AND-03) | PASS | After rebooting only the dedicated QA emulator, the retained allowlist blocked `example.com.example.org` without receiving a server policy. This verifies local restart retention, separate from staged reconnect and policy delivery. |
| Chrome and Edge browser enforcement | BLOCKED | A dedicated Windows QA environment is needed for machine policy writes and real browser navigation. No Windows block screenshot is available. |
| Physical devices and production | NOT TESTED | No physical or live-server testing was part of this local run. |

- Android QA APK `dist/DeviceAgent-1.0.7-website-management-qa-debug.apk`. Package `com.company.deviceagent`, version `1.0.7`, version code `8`, HTTPS URL `https://qa.example.test`. APK Signature Scheme v2 verified. APK SHA-256 `C7EF2166B15F5B00BA9480D7AD34219C8ED8CC8E4D5C01284B6C3732500CF5C3`. Signing certificate SHA-256 `5880c8c49a0d98c9190cf8349ffe0a60e71dfe2035901c37292ffc5e734b14d2`.
- Windows portable QA ZIP `dist/device-agent-20261229-1443.zip`. Packaged 46 files including the new registry and policy modules. HTTPS URL `https://qa.example.test`. ZIP SHA-256 `603152C99D3F75B4E00266598A07446A8BF386AF7125A1D4E69C5BC765106681`. The ZIP is not a signed installer.

## Source inventory

| Area | Created | Modified |
|---|---|---|
| Laravel API and policy administration | `app/Http/Controllers/Admin/WebsitePolicyController.php`, `app/Http/Controllers/Api/WebsitePolicyController.php`, `app/Services/WebsitePolicyState.php`, `app/Services/WebsiteRules.php` | `routes/api.php`, `routes/web.php`, `app/Models/Scopes/OrganizationDeviceScope.php`, `app/Services/AndroidManagementAuthorization.php` |
| Dashboard and database | `resources/views/admin/website-management.blade.php`, `database/migrations/2026_12_29_000001_create_website_management.php` | `resources/views/components/layouts/admin.blade.php` |
| Android agent | `WebsitePolicy.kt` | `AgentService.kt`, `Api.kt`, `Store.kt`, `WorkBrowserActivity.kt` in the Android agent package and `android-agent/app/build.gradle.kts` |
| Windows agent | `agent-node/website_policy.js`, `agent-node/website_policy_registry.js` | `agent-node/agent.js`, `agent-node/policy_manager.js` |
| Tests and evidence | `tests/Feature/WebsiteManagementTest.php`, `WebsitePolicyTest.kt`, `WebsiteBrowserInstrumentation.kt`, `agent-node/test_website_policy.js`, this report and captured screenshots | |

## QA and manual acceptance checklist

| ID | Procedure | Expected evidence |
|---|---|---|
| WA-LAR-01 | Load the dashboard with a synthetic QA organization. Create a policy, change its mode or rules and publish again. Open the first version in two windows and submit both. | Screenshot of the dashboard and version history. The second stale submit receives 409. |
| WA-LAR-02 | Bind one QA Android and one QA Windows device. Assign a platform policy, then a group policy and then a device policy. Remove the direct assignment. Test an unrelated administrator with a copied URL. | Effective revision follows precedence, and cross-organization URL and CSV requests are rejected. |
| WA-AND-01 | On an isolated Android 14 emulator, open **Device Agent → Work Browser**. Assign allowlist mode with one approved test host. Enter an unapproved URL and an approved-host look-alike. | Capture the access-restricted message for each. |
| WA-AND-02 | Open a simple approved HTTPS page. Follow one approved link and one unapproved link. Use a controlled approved URL that returns a redirect to an unapproved host. | Approved static page renders. Blocked URLs and redirect targets show the restriction message. |
| WA-AND-03 | After acknowledgement, disconnect the QA emulator from the management endpoint, keep Internet access for test sites, close and reopen Work Browser, then restart the emulator. Reconnect and publish unrestricted. | Restriction survives loss of server access and reboot. WebView returns after the unrestricted acknowledgement. |
| WA-AND-04 | Test blocklist mode, observation consent, and reporting with consent disabled. On a separately authorized disposable Fully Managed emulator, apply existing test browser suspension and kiosk policies separately. | Block decisions are real and scoped to Work Browser. No new events reach the report after reporting is stopped. Device-level DPC state remains independently observable. |
| WA-WIN-01 | In a dedicated Windows VM install Chrome 86+ and Edge 77+ and take a VM snapshot. Enroll a QA-only agent pointed at staging, then assign allowlist mode. Open `chrome://policy` and `edge://policy`, reload policies, then open one approved and one unapproved HTTPS host in each browser. | Capture effective source and status plus actual allowed and blocked navigation in each browser. |
| WA-WIN-02 | Repeat with a blocklist, restart browsers and VM, disconnect the management server, and then roll back to unrestricted. Introduce a controlled third-party policy in the VM. | Restrictions remain offline, rollback removes only agent-owned filters, and the external policy reports Conflict or is preserved. |
| WA-REG-01 | In staging repeat telemetry, Android enrollment and recovery, management heartbeat, kiosk, screen view with consent, Windows activity and RustDesk checks. | Capture actual device and dashboard outcomes. Local automated regression tests are a separate evidence category. |

![Website Management dashboard rendered from the authenticated Laravel route with synthetic QA records](screenshots/WA-LAR-01_dashboard.png)

The dashboard screenshot came from the Laravel route using disposable SQLite and was captured by Chrome. The following screenshots capture native Android 14 emulator behavior under the synthetic allowlist. The first two instrumentation runs stopped before navigation because of an emulator fingerprint check and then test-process initialization. After correcting both harness prerequisites, the test reported `PASS: Blocked unapproved hostname and opened approved HTTPS page in Work Browser.` The first approved-page screenshot exposed stylesheet source in the text renderer. The final APK omits source-only HTML elements. A retest initially matched a title that existed only in the HTML head. Matching the visible body text instead verified the final APK: the cached allowlist survived the QA upgrade, the look-alike hostname was blocked, and the approved page rendered without stylesheet text. [Before the display fix](screenshots/WA-AND-02_before_display_fix.png).

![WA-AND-01: Work Browser blocked an unapproved hostname on the Android 14 QA emulator](screenshots/WA-AND-01_blocked.png)

![WA-AND-02: Work Browser opened the approved Example Domain HTTPS page on the Android 14 QA emulator](screenshots/WA-AND-02_allowed.png)

![WA-AND-03: Work Browser retained the allowlist after reboot and blocked a look-alike hostname](screenshots/WA-AND-03_reboot_policy_retained.png)

Evidence captured on 29 December 2026, local time (UTC+05:30). One passing instrumentation run also captured an Android System UI timeout dialog obscuring the page; the screenshot is retained as environment evidence. [System UI diagnostic](screenshots/WA-AND-04_system_ui_dialog.png).

## Reproduce local validation

Use PowerShell from the repository root. These commands use a disposable test database and build exclusively for an isolated QA host. Replace `https://qa.example.test` only with the approved staging hostname.

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = ''
$env:APP_CONFIG_CACHE = Join-Path ([IO.Path]::GetTempPath()) ('website-test-' + [guid]::NewGuid())
php -d extension=intl vendor/bin/phpunit

$env:JAVA_HOME = 'C:\Program Files\Android\Android Studio\jbr'
$env:ANDROID_HOME = Join-Path $env:LOCALAPPDATA 'Android\Sdk'
Push-Location android-agent
.\gradlew.bat --offline --no-daemon --console=plain '-PSERVER_URL_DEBUG=https://qa.example.test' :app:testDebugUnitTest :app:assembleDebug
Pop-Location

Push-Location agent-node
node --test test_website_policy.js
npm test
Pop-Location
.\agent-node\make-package.ps1 -ServerUrl 'https://qa.example.test'
```

The full Windows check also ran the test scripts outside the default npm target. Use the existing project installation workflow on an isolated Windows VM. Its normal service data directory holds `website-policy.json` alongside other agent state.

## Deployment and rollback checklist

1. Provide an isolated QA server with a valid HTTPS hostname and representative database engine. Use synthetic users and approved QA devices only. Confirm the published browser and DPC limitations with the pilot owner.
2. Review the Git diff, back up and rehearse the additive migration on the target database engine, and verify that groups and membership assignments are intentional. Deploy server code and migrate together during the approved staging window. Rebuild frontend assets using the existing Vite workflow.
3. Build the agents for the actual QA hostname. The locally built artifacts use the reserved placeholder `https://qa.example.test`. Use the authorized signing workflow. Keep older agents enrolled while testing the additive API. Start with one opted-in device per platform.
4. Verify the manual cases and capture screenshots with timestamps, test IDs and secrets masked. Record the browser policy source and the observed navigation separately from each registry acknowledgement.
5. To roll back behavior, publish and assign an explicit unrestricted version to affected QA devices or restore the desired previous policy. Verify current acknowledgement and real browsing before replacing an agent or backend. Keep the service policy journal until removal is verified. If an external policy conflict or interrupted journal exists, review the browser policy UI and the agent's ownership record before changing any values.
6. Back up the six feature tables before a schema rollback. The migration's down operation removes those tables and their Website Management history. Do not roll back the schema while agents still enforce restrictive cached policy.

## Remaining scope and readiness estimate

The remaining acceptance gates are real Chrome and Edge enforcement, trusted staging end-to-end agent synchronization, Android staged reconnect and Fully Managed companion-control testing, and a production-equivalent database rehearsal. Restricted Android interactive pages, approved downloads, and device-wide alternative-browser controls are gaps if those are required for this release. Broader network filtering would need its own design and review. Budget approximately 2–4 QA days after staging and the Windows VM are available for the implemented scope. Closing interactive browsing, downloads or application-control gaps requires separate implementation estimates.

## Vendor references

- [Android WebViewClient behavior and redirect limitations](https://developer.android.com/reference/android/webkit/WebViewClient)
- [Chrome enterprise URL filter format](https://support.google.com/chrome/a/answer/9942583?hl=EN)
- [Chrome URLAllowlist support](https://chromeenterprise.google/intl/en_uk/policies/url-allowlist/)
- [Microsoft Edge URL filter format](https://learn.microsoft.com/deployedge/edge-learnmmore-url-list-filter-format)
- [Microsoft Edge URLBlocklist behavior and limits](https://learn.microsoft.com/en-us/deployedge/microsoft-edge-browser-policies/urlblocklist)
