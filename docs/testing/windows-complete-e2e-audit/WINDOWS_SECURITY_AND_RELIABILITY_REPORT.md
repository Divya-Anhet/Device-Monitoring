# Windows security and reliability

This audit reviewed the Windows Agent entry points, Laravel route middleware and request/form validation, command results and agent-side execution. No security controls were modified. Windows native behavior is still subject to the [native verification checklist](WINDOWS_END_TO_END_TEST_REPORT.md).

| Area | Implementation or fresh evidence | Release restriction |
|---|---|---|
| Windows identity | Consumable enrollment ticket and scoped bearer token. Backend fixtures exercise lifecycle. C# service and Node secret-store tests exercise temporary DPAPI/config and re-enrollment paths. | Verify production-like LocalSystem identity, ACLs, updates and prior Agent behavior in the lab. |
| Device authorization | Device token middleware on telemetry, command result and policy. Website management has organization binding. Global core admin authorization and website organization membership are separate scopes. | See GAP-26 before making tenant access claims for core Windows CRUD and reporting. |
| Privileged operations | Approved command types and structured parameters, expiry, dedicated app identity safeguards, HTTPS and installer integrity controls. Wipe requires deployment, device and feature conditions. | GAP-16 and GAP-17 affect outcome reporting. Keep wipe disabled. |
| User presence and consent | Separate screen and remote-support state and consent, indicators and audit records. Browser fixture confirms report surfaces, backend checks validate consent and expiry. | Verify indicator and discard behavior independently on a dedicated Windows device. |
| Policy state | Legacy profiles write Chrome and Edge browser registry policies. Website Management tracks its scoped inputs and verifies Windows registry readback. | GAP-18/GAP-19 and native policy restoration require release decisions. |
| Runtime | Service launcher, watchdog, single instance, helper IPC, log rotation at 5 MiB with one previous file, activity queue retry. Agent fixtures include mocked-service 401 and process-path tests. | Native SCM recovery, signed artifact upgrade, resource trends, reboot, sleep, session changes and multi-day soak require measurements. |
| Distribution | Inno Setup source, runtime staging and C# service build path inspected. Service C# compiled for isolated fixture tests. | No signed installer was built or verified in this audit. Stage a signed x64 setup package, record signer and hash and execute current/previous version tests before rollout. |

### Evidence preservation

The staged acceptance run should record Windows version/edition, installer hashes, certificate identities, feature flags, user privilege and consent mode, clock reference, timestamped dashboard and OS proof, and sanitized correlated logs. Use synthetic identities and test fixtures. Revert dedicated VM snapshots and dispose of staged data when finished.

### Historical evidence

Prior Windows reports, tests and screenshots are context for implementation coverage. This audit does not count them as fresh native proof. The [current regression evidence](WINDOWS_REGRESSION_TEST_RESULTS.md) records only executions from this audit.
