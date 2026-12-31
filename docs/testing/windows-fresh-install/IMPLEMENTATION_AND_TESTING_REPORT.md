# Windows Agent fresh setup and upgrade verification

**Status:** QA candidates built. Isolated automated checks passed. Installation on a clean Windows guest, controlled live QA, and employee rollout approval remain pending.

## Artifacts

| Delivery | Build | SHA-256 |
| --- | --- | --- |
| [Fresh Windows x64 Setup EXE](../../../dist/DeviceAgent-Setup-20261231-enrollment1-fresh-windows-x64.exe) | 20261231-enrollment1-fresh | CC455782772A822F061EC2532AFFC6A15B14C76896032EE88AD2C670074DFADC |
| [Windows x64 in-place upgrade ZIP](../../../dist/device-agent-20261231-enrollment1-upgrade-windows-x64.zip) | 20261231-enrollment1-upgrade | 7BE68DDAA004D122EF6CC98790B86EB7CC4735B60E660FF300F8DFCCEB9FC910 |

Both use agent package version 1.0.5. Use the build ID and file hashes to distinguish releases. The fresh installer embeds its build ID in the EXE product-version text. The ZIP includes upgrade-build.json. The unchanged service executable is the verified svc4 binary, SHA-256 ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08. Both bundle Node.js v26.14.0 x64 and its dependency tree. The requested management origin is https://deicemonitoring.duckdns.org. [Setup checksum](../../../dist/DeviceAgent-Setup-20261231-enrollment1-fresh-windows-x64.exe.sha256) · [Upgrade checksum](../../../dist/device-agent-20261231-enrollment1-upgrade-windows-x64.zip.sha256) · [Setup manifest](../../../dist/20261231-enrollment1-fresh-manifest.json) · [Upgrade manifest](../../../dist/20261231-enrollment1-upgrade-manifest.json)

**Signing:** The candidate Setup EXE reports Authenticode NotSigned. The portable Inno Setup 6.7.4 compiler came from the vendor's signed distribution and reported non-commercial mode. Use the organization's approved build-tool licensing and Authenticode signing process before employee distribution. Rebuild or sign using the approved process, then republish the resulting checksums and repeat acceptance on the exact distributable bytes. [Inno Setup downloads](https://jrsoftware.org/inno-setup/downloads) · [Build evidence](BUILD.txt)

## Fresh installer behavior

- The elevated x64 Setup targets Program Files\DeviceAgent. It requires interactive acknowledgement of the monitoring notice and rejects the presence of an Agent service, Agent task, application directory, prior ProgramData state, or known per-user Agent directory. Existing installs take the ZIP path.
- Setup checks for a usable local enrollment port and creates ProgramData\DeviceAgent with protected Administrator and SYSTEM ACLs before launching the service. It registers DeviceMonitoringAgent as Automatic under LocalSystem and installs a SYSTEM watchdog that can start the matching stopped service. The service verifies its own local enrollment listener before Setup offers the browser page.
- The employee opens DeviceAgent Enrollment from Setup or Start and enters the one-time ticket at localhost. The page shows the baked management origin. The service serializes submissions and persists the returned credential via the existing CurrentUser DPAPI store before reporting success. Under SCM that DPAPI identity is LocalSystem. An accepted server enrollment with a local credential persistence failure requires IT review.
- New setups place activity and rejected-activity queues in ProgramData using a persistent layout marker. Existing service installations retain their legacy activity paths. The fresh package retains employee transparency, consent prompts and the visible screen indicator. Its notice discloses temporary storage of the latest live frame.
- Uninstall removes the local service, watchdog, binaries and shortcut. It preserves the protected state and leaves the backend record under IT control. The fresh Setup consequently refuses to overwrite preserved state on a subsequent run.
- Setup declares Windows 10 build 17763 or later on x64. Node's documentation for the bundled release lists Windows 10 x64 in its supported platform table. Actual Setup and behavior on Windows 10 and Windows 11 remain acceptance tests. [Bundled Node version and supported platforms](https://github.com/nodejs/node/blob/v26.14.0/BUILDING.md#supported-platforms)

## Isolation and verification

| Coverage | Result |
| --- | --- |
| Setup compilation, package identities, hashes and manifest | Passed. Installer code compiled; the upgrade archive was read back and verified against its staged payload. The enrolled host was used only for a read-only duplicate preflight, which rejected its existing service. Setup and uninstall were not run there. |
| Windows suite | 17 files passed from the upgrade payload in temporary directories. It verified the loaded native active-win dependency, named-pipe ACL/PID rejection, heartbeat and relay regressions, and a synthetic fresh-enrollment scenario. |
| Enrollment and persistence | The loopback fixture exercised the actual enrollment page endpoint in service mode with synthetic tickets. A concurrent POST was rejected before forwarding, two distinct fixture UIDs were assigned, Windows DPAPI saved the credential without writing it into config.json, and restarting the fixture child resumed the same enrollment. The DPAPI test used the local test account; the clean-guest LocalSystem check remains pending. |
| Laravel regressions | 45 tests and 530 assertions passed against SQLite in memory, covering enrollment, screen viewing, isolation, Current Activity, Windows policy-related behavior, and website management. |
| Existing-service upgrade and rollback | File-only replay checks applied the allowlisted payload and restored old files against svc1 and svc4 fixtures. The fixture credential, identity, server config, queue and history bytes were preserved. Actual Windows service upgrade/restart and rollback remain guest acceptance items. |
| GAP-20 / GAP-21 | The prior svc4 native service binary was retained. The packaged heartbeat and screen-relay tests passed again. The prior investigation includes the compiled native-pipe test, real Laravel/headless Chrome viewer, and 30-minute 25-second loopback soak on svc4. Full native screen and live acceptance remain open. |

[Windows regressions](WINDOWS_REGRESSION.txt) · [Laravel regressions](LARAVEL_REGRESSION.txt) · [Package and rollback verification](PACKAGE_AND_ROLLBACK.txt) · [Previous heartbeat and screen-view results](../windows-heartbeat-screen-view-fixes/IMPLEMENTATION_AND_TESTING_REPORT.md)

## Acceptance and deployment requirements

1. Use the [official-image Windows VM and step-by-step manual QA procedure](VM_AND_MANUAL_QA.md). A disposable Windows guest or approved image is still pending. Verify a real installation, LocalSystem state and permissions, enrollment with the isolated backend, automatic restart after reboot, heartbeat and foreground transitions, interactive consent/denial and frame display, Chrome and Edge enforcement, and service upgrade/rollback. The production origin package has no entitlement to run against production tickets.
2. For incumbent endpoints use the [in-place upgrade and rollback runbook](UPGRADE_AND_ROLLBACK.md). It verifies the ZIP and baseline registration, snapshots state, and preserves the current service account, watchdog settings, server configuration, UID, DPAPI credentials, offline queues and command history.
3. The agent uses the existing API endpoints. Accurate viewer states, the first-frame timestamp and server-side stalled-stream cleanup depend on deploying the companion Laravel changes and applying the first-frame migration and standard scheduler on the target backend. Perform that deployment separately under the approved backend rollout process.
4. For historical incident attribution, obtain the [exact backend and endpoint evidence for Device 7, session 23](GAP20_GAP21_EVIDENCE_REQUEST.md). The controlled reproductions established several concrete defects. Determining the actual trigger on Bhuvi and whether both incidents shared it still requires the original redacted Windows logs and matching backend request records.

No production deployment, enrollment, live service restart, or Git push was performed.
