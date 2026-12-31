# Windows Agent heartbeat and Screen View investigation

**Status:** Local verification passed for the isolated test scope. Controlled live QA and confirmation of the incident triggers remain pending. The enrolled QA endpoint, production service, production database, and Git remote were outside the test scope.

## 1. GAP-20 Ã¢â‚¬â€ Heartbeat stall

The archived 20261229-1443 package already contains the overlapping-tick warning. A 3-second cadence with a 3.9-second in-flight cycle can produce the warning even while requests continue to succeed. The warning shows that the single-flight guard skipped a tick. Identifying the operation that stopped making progress on Device 7 requires the incident logs.

The original guard covered offline unlock uploads, Windows telemetry and synchronous subprocess probes, the HTTP exchange, remote command execution, lock reconciliation, and response handling. An unresolved telemetry promise or blocked subprocess could therefore prevent a new heartbeat indefinitely. Network and command delays could also hold the guard well beyond a configured interval. The old service wrapper redirected stderr without draining it and wrote helper directives synchronously from its stdout reader. It tracked whether the Node process exited. The scheduled watchdog checked whether the Windows service was running. Both checks measured process or service state. The replacement wrapper also measures local event-loop progress.

A second defect in the original HTTP client was confirmed in loopback. With a caller signal supplied, the built-in request timeout was ignored. On a successful response whose headers arrived but whose JSON body never finished, the old client waited until the caller aborted at 603 ms and then returned null. The same 100 ms deadline rejected with TimeoutError in 114 ms after the fix. The original heartbeat did not supply an external signal and normally had the client's default 15-second fetch deadline. The loopback result therefore establishes a request cancellation defect, while the wider guard and synchronous operations explain how a heartbeat could still stall outside that deadline. [Baseline diagnostics](BASELINE_DIAGNOSTICS.txt)

The live evidence establishes a Running service, a live child PID, prior heartbeat and activity success, and a TCP connection to port 443. It does not establish whether the final stall was a local wait, a service-pipe blockage, a TLS or HTTP error, or backend/proxy latency. An archived log excerpt and request correlation are needed to assign the precise live trigger.

## 2. GAP-21 Ã¢â‚¬â€ Consent active with no frames

The baseline's screen state log read the service-core ScreenManager. In Windows Service mode the interactive helper owns the screen stream, including the indicator, while the service core relays the helper's frame to the API. Consequently, server session 23 could be active and a banner could be visible while the core printed active_session_id null. That field did not measure frame delivery.

The baseline capture script also checked for any visible LogonUI process, regardless of its Windows session. An isolated reproduction caused the old preflight to reject an otherwise unrelated session's synthetic LogonUI with exit code 2. The new capture runs only outside Session 0 and requires the helper's current input desktop to be Default both before capture and before emitting the JPEG. The synthetic preflight test establishes that the old guard could suppress every frame. Whether Device 7 hit that preflight branch remains pending the incident logs. [Baseline diagnostics](BASELINE_DIAGNOSTICS.txt)

The original viewer treated server status active as Viewing even when frame_count was zero. Without a decoded frame or terminal status, it displayed an open-ended first-frame spinner. This mismatch is independently confirmed in the source. The new viewer distinguishes consent, waiting, displayed frames, interruption and terminal status.

## 3. Relationship between the gaps

A shared live trigger remains unconfirmed. A stalled service child or pipe could impede both heartbeats and uploads. A native fixture independently reproduced a blocked reply on a synchronous named-pipe handle when the helper stopped sending messages and waited for its acknowledgment. In that state the service's next pending read could block the reverse write. The new overlapped pipe allows reads and writes to progress independently. Conversely, a capture or frame upload failure can leave a server session active with no frames while heartbeats continue. The fixes address both paths independently. An acknowledgment failure after a stored frame cannot explain a blank Last Frame by itself. The guarded Windows capture failure, missing relay directives and backend/proxy compatibility remain separate investigation branches until the live logs can be correlated.

## 4. Implementation

| Files | Changes |
| --- | --- |
| agent-node/heartbeat_loop.js, agent.js, api.js | One request and one timer, start-to-start scheduling using the latest 5/3/5 interval, combined shutdown cancellation and request/body deadlines, sanitized diagnostics, asynchronous telemetry and capability probes, separate response/control work. |
| agent-node/offline_unlock_queue.js, commands.js, app_deployer.js, rustdesk_manager.js | Offline-unlock ordering retained before lock reconciliation. Appended entries survive a pending upload. Installer and wipe subprocesses are asynchronous. RustDesk process operations have finite timeouts. |
| agent-node/service/DeviceAgentService.cs, ipc_bridge.js | Overlapped duplex IPC, UTF-8 byte framing, verified Windows session tag, bounded per-helper outgoing queue, independent stdout and stderr drains, helper liveness, and recovery when a Node process stops sending a local pulse for 60 seconds. Exit 78 still suppresses Node relaunch. |
| agent-node/service_screen_relay.js, session_helper_agent.js, screen_manager.js | Per-request employee consent in service mode, a relay bound to one helper and server session, server-active gating, bounded frame acknowledgments, a renewable 15-second local authorization lease, and cancellation on closure or scope change. |
| agent-node/screen_capture.ps1, screen_indicator.ps1 | Capture requires an active interactive Windows session and its Default input desktop. Capture produces bounded in-memory JPEG output. The visible indicator must report ready before capture. Parent-pipe closure lets the indicator close if its helper exits. The existing employee consent prompt remains in use. |
| Laravel ScreenSession controllers and model, DeviceEnrollmentController, routes/console.php, first_frame_at migration | True first-frame and latest-frame timestamps, storage failure handling, current active/authorization checks for frame retrieval, an explicit viewer state, and bounded Windows stalled-stream maintenance. Existing device upload and administrator retrieval routes are used. |
| resources/views/admin/screen-sessions/show.blade.php | Single-flight, bounded status and frame fetches, browser object URL cleanup, and distinct consent, first frame, interruption, failure and end messages. |
| agent-node/test_gap20_heartbeat.js, agent-node/test_gap21_screen_relay.js, tests/Feature/ScreenViewingTest.php | Targeted tests for header/body stalls, cancellation, dynamic cadence, concurrent activity, changing fixture frames, denial, revocation, first/latest timestamp and viewer rendering. |

## 5. End-to-end frame path

1. The authenticated administrator requests viewing through the local Laravel admin route. The device receives the requested session through an authenticated heartbeat. The relay directs the prompt to the Windows helper that owns the attempt.
2. Explicit Allow is relayed through the existing device API. The local decision and the server's subsequent active state are required. Capture waits for the indicator's readiness signal. A denial creates no capture or upload.
3. The helper captures from its interactive desktop. The native IPC forwards a bounded message tagged with the pipe's verified Windows session. The relay checks the matching active session and sends the JPEG with the device bearer token and an image/jpeg content type.
4. Laravel checks device ownership, session status, authorization, lock, duration, JPEG signature and configured size. A stored frame advances first/latest timestamps and count. The admin frame route fetches it only for an authorized, still-active session.
5. A separate headless Chrome with a temporary profile opened the real Laravel viewer. The displayed image decoded to different pixel values across uploaded frames. Administrator stop cleared the image in the browser, and subsequent frame upload and retrieval were rejected. [Headless browser evidence](HEADLESS_LARAVEL_VIEWER.txt)
6. The exact packaged executable passed a native named-pipe round trip with a 128 KiB message, a UTF-8 character split between chunks, authenticated Windows session tagging and a targeted acknowledgment while the helper waited. [Compiled IPC check](NATIVE_PIPE_VERIFICATION.txt) Â· [Reproducible native fixture](test_native_pipe.ps1)

Actual Bhuvi desktop pixels, employee dialog presentation and banner rendering still require a controlled manual run. Local fixtures use generated 2Ãƒâ€”2 JPEGs and a simulated interactive helper. Visual acceptance uses the separate controlled run. The published frame path still depends on the live proxy forwarding authenticated POST bodies, the deployed Laravel revision, the configured limits, and writable shared/private storage used consistently by upload and retrieval workers.

## 6. Heartbeat stability and soak

**PASS.** The continuous final soak ran for 30 minutes 25 seconds. It observed 423 heartbeat attempts, 73 screen-session attempts, 212 accepted synthetic JPEG frames, and 603 activity batches. The largest interval between heartbeat starts was 8268 ms, including the deliberately hanging HTTP response. The agent recovered, the denied request produced zero frames, and the pending capture was cancelled on stop.

The final loopback soak ran the real Windows agent entry point with --service --mock, local fixture credentials and data, simulated helper messages, and two generated JPEGs. The targeted tests separately verify slow or hanging headers and bodies, caller cancellation, network disconnect/reconnect, continued offline journal processing, and failed capture cleanup. Measured heartbeat starts were 5,003 ms, 3,000 ms, and 4,999 ms apart as the server cadence changed. [Cadence and failure evidence](CADENCE_AND_CAPTURE_FAILURE.txt) The compiled watchdog test separately stalled the Node event loop, observed a child relaunch after its local pulse expired, and verified that the relaunch was suppressed after exit 78. The `heartbeat` request has an 8-second deadline, including the body. The watchdog probes the event loop without treating a network outage as a stalled process. [Windows regression and watchdog evidence](WINDOWS_REGRESSION.txt) Ã‚Â· [Final soak](FINAL_LOCAL_SOAK.txt)

## 7. Consent, stop and privacy

Service-mode viewing requires an interactive Allow for that particular request. A server status of active alone cannot start capture. A visible indicator is required before any capture. Denial, helper loss, scope change, local lock, cancellation, expiry, and failed frame delivery have bounded termination paths. Closing locally aborts capture and frame upload; the administrator stop transaction removes the stored frame and rejects subsequent uploads. While an endpoint learns remote revocation through heartbeat or an upload rejection, a capture or network operation already in flight may finish locally before the revocation reaches it. The server accepts and serves no new frames after the stop transaction commits. Browser state drops the prior frame on a terminal status or status-fetch failure.

DPAPI and service identity remain as installed. This build keeps the pre-existing HTTP 401 behavior that can clear local enrollment state prior to exit 78. The command runbook requires a healthy pre-upgrade heartbeat and a protected same-machine snapshot.

## 8. Regression results and live acceptance

| Area | Isolated local verification | Separate live QA acceptance |
| --- | --- | --- |
| Windows suite | 14 existing and two targeted files passed. Native ACL self-test and compiled child watchdog passed. | Pending on Device 7. |
| Laravel suite | 30 tests and 455 assertions passed locally. The real loopback server exercised the device and admin HTTP routes. Headless Chrome decoded changing pixels and cleared the frame on stop. | Confirm the deployed application revision, frame endpoint behavior, proxy limits, storage, and scheduler. |
| WIN-01 | Changing synthetic JPEGs decoded in Chrome. Consent, denial, retrieval, expiry, stalled capture, cancellation and post-stop upload rejection passed. | Employee clicks Allow for a fresh session. Open Notepad with synthetic text and change it. A separate authorized browser must show the changing frame and advancing timestamps. Verify continued heartbeat and activity, stop and confirm banner removal, then deny a separate request and verify zero captured/uploaded frames. Repeat with helper interruption, network loss and expiry. |
| WIN-02 | Notepad, Calculator and Chrome fixture observations passed through the helper/agent; Laravel separately validated the Current Activity payload shape. | Verify the three real foreground transitions, title and start timestamp during and after live viewing. |
| WIN-03 | Windows mocked registry policy regression and Laravel website tests passed. | Verify device-specific Chrome and Edge assignments, acknowledgement and real enforcement. Restore only temporary QA policy assignments using the approved QA process. |
| GAP-20 | Loopback body stall, disconnect/reconnect, cadence changes, independent activity, repeated screen sessions and compiled watchdog tested. | Verify a fresh heartbeat before upgrade and continuous device reporting during and after the controlled live sessions. |
| GAP-21 | Synthetic screen-frame path and rendered viewer verified against real local Laravel. | Verify native screen capture, banner and admin rendering on the authorized laptop. |

## 9. Live evidence still needed

Collect the redacted incident window from agent.log, agent.log.1 and service.log before any restart, if it was preserved. Correlate the last successful heartbeat, frame attempt, helper lifecycle and HTTP status with the production proxy/Laravel request or error logs for the same session and time. Useful distinguishing evidence includes whether frame uploads reached ingress, their response status and request length, whether Laravel accepted and stored a frame, and whether the viewer requested it. Comparing the deployed backend revision and configured frame limits to this repository is also required. Leave tokens, DPAPI data, payloads, usernames and actual screen contents out of the evidence. A read-only check confirmed the service registration on the host. Protected ProgramData logs require access through the authorized collection process.

## 10. Artifact, upgrade and backend rollout

- Build identifier **20261231-0917-svc4-g20-g21**. Package version **1.0.5**.
- [Windows x64 Service upgrade ZIP](../../../dist/device-agent-20261231-0917-svc4-g20-g21-windows-x64-upgrade.zip)
- ZIP SHA-256 **7FB21CCC02603D1A9A5E9B19E343BE28AA045D7F42543F1FB7B49AB3FC499A97**.
- Service executable SHA-256 **ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08**.
- [Application file manifest](APPLICATION_FILE_MANIFEST.json) Ã‚Â· [ZIP checksum file](../../../dist/device-agent-20261231-0917-svc4-g20-g21-windows-x64-upgrade.zip.sha256)
- [Exact PowerShell upgrade and rollback runbook, with state and credential inventory](UPGRADE_AND_ROLLBACK.md)

The bundle includes the compiled .NET Framework service, application files and the same Windows x64 Node.js v26.14.0 dependency tree as the previous verified upgrade. The test run checked 153 installed lock entries and imported the native active-win module. The runbook verifies the existing service registration and installed dependency compatibility; it keeps the existing runtime and build_config.json. Identify the updated build by the ZIP manifest and the installed executable hash, because both releases report version 1.0.5.

The agent speaks the existing backend routes and can be evaluated against the existing backend API. The accurate dashboard lifecycle, first-frame timestamp column, server-side stalled Windows cleanup and tighter frame retrieval checks require the companion Laravel code and additive migration. Deploying those changes and applying the migration is a separate authorized server rollout. Work was limited to workspace code, local fixtures and upgrade artifacts.
