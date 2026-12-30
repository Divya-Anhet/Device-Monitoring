# Windows remediation plan for approval

**Recommendation: keep the unrestricted Windows release at NO-GO.** Keep Windows wipe disabled. Authorize the lab and agree on the tenant model first. Then fix the command-result contract and policy recovery before widening the release. This document proposes changes only.

The seven original audit reports were reviewed. The baseline was `Yash-dm` at `e620883f` with the pre-existing GAP-15 worktree. The source references below point to the inspected checkout and may move once remediation starts. The audit recorded 206 Laravel tests, 14 Windows Agent fixture scripts, 25 Chromium page cases and a synthetic command lifecycle. Zero native Windows flows passed. Preserve those evidence levels through implementation and review.

## Approval and implementation sequence

| Order | Scope | Decision or exit gate |
|---|---|---|
| 0 | Release safeguards and lab | Keep Windows wipe disabled. Confirm isolated x64 staging, recovery console, Windows editions, approved signed current/previous installers and snapshot access. Set feature flags and create a rollback rehearsal in staging before testing. |
| 1 | GAP-26 authorization | Approve the roles, organization ownership and treatment of existing unscoped devices before adding tenant-facing operations. Validate server-side access before enabling any new route. |
| 2 | GAP-16, GAP-17 command-result integrity | Implement a versioned Windows acknowledgement/completion contract. Introduce restart verification first and use the same state semantics for disabled wipe. Keep wipe behind a separate release decision. |
| 3 | GAP-18, then GAP-19 browser policy | Establish ownership and drift handling on the Agent before allowing withdrawal and rollback through Laravel. |
| 4 | GAP-22, then GAP-23 inventory and apps | Establish trustworthy scan outcomes and freshness before turning app observations into verified command outcomes. |
| 5 | GAP-20, GAP-21, GAP-27 scope and reporting | Prerequisites for accurate browser and historical reporting. Safe copy and reporting work can run in parallel once access and data boundaries are agreed. |
| 6 | GAP-24, GAP-25 product scope | Accept explicit exclusions for the release or approve individual requirements. Keep this work out of corrective patches. |

### Shared implementation and rollback gates

- Use additive migrations. Test old Agent/new server and new Agent/compatible server. Deploy new semantics in staging with capability negotiation and controls defaulted off. A legacy Agent's optimistic reply must not be presented as native verification. Keep existing Android command, browser and reporting behavior in the regression run.
- Before staging a change, save the release manifests, data snapshot and relevant policy state. Rollback stops new issuance or configuration publication first, then reconciles outstanding commands, sessions and managed state. Keep evidence and historical audit data. Prefer leaving additive schema in place during a code rollback. Never reopen authorization or restore destructive defaults to recover a feature.
- Release proof requires actual execution under the target Windows version and privilege, an independent Windows observation, and the matching dashboard/API and available audit evidence. Use the [75-feature checklist](WINDOWS_E2E_VERIFICATION_CHECKLIST.md). Capture and redact screenshots. Obtain separate permission for lock, reboot, policy mutation, Agent removal and wipe. No changes on the working machine or production are part of this proposal.

## GAP-26 — Core Windows device routes use a global admin boundary

**High.** Prevents offering tenant isolation for core Windows device discovery, control, monitoring, support, assets and exports. The shared super-admin middleware grants global admin access. Website Management applies an organization binding separately. Core Windows device queries, command targets and associated reporting do not inherit that binding as a canonical ownership decision. This is a scope/design gap in the existing global-admin deployment. [Web routes](../../../routes/web.php#L40) · [Admin middleware](../../../app/Http/Middleware/EnsureIsSuperAdmin.php#L14) · [Device index](../../../app/Http/Controllers/Admin/DeviceController.php#L35) · [Command target](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L23) · [Website policy state](../../../app/Services/WebsitePolicyState.php#L13) · [Reports](../../../app/Http/Controllers/Admin/ReportController.php#L133)

- **Permanent fix.** Agree on a canonical organization owner for each Windows device, plus an explicit platform-admin role and audited support access. Add an additive ownership migration and backfill only from verified mappings. Leave unresolved rows in restricted reconciliation. Apply reusable policies and scoped queries to provisioning, device and child records, employee/asset actions, support, browser keys, reports/CSV, search, audit and enrollment-related actions. Bind tickets and changes of ownership to the approved organization and define what happens to previously issued credentials, pending jobs and historical records. Preserve device-token ownership guards.
- **Dependencies.** First remediation wave. Required before tenant-facing work in GAP-16/17/19/21/22/23 and any cross-organization feature request. Independently preserve existing Website Management membership behavior.
- **Automated.** Two organizations plus unbound data and a legitimate platform admin. Test role/CSRF, index and detail parity, nested records, filter suggestions/export, old tickets, transfer and replay, unauthorized write and audit scope. Test SQLite and staging MariaDB, with legacy Android routes in regression.
- **Native.** Enroll one test VM per tenant and confirm scoped dashboard, consent/support and ordinary telemetry continue to work after backfill. Verify server denial with synthetic accounts and prove the other VM remains unaffected.
- **Accept and roll back.** Every core surface honors the agreed role/tenant matrix and unbound devices are safely reconciled. If defects arise, pause affected tenant operations and preserve denials, mappings and audit records. Use the previous release only with tenant access held closed until a corrected gate is deployed.

## GAP-16 — Restart result precedes restart

**High.** Restart and command history can show completion before the Windows operation starts. The Agent posts a terminal success before invoking restart. Laravel records completion and rejects subsequent results after the command exits the sent state, so even a later reported failure cannot repair it. [Windows command](../../../agent-node/commands.js#L154) · [Heartbeat dispatch](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L487) · [Result update](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L856) · [Result request](../../../app/Http/Requests/Api/UpdateCommandResultRequest.php#L23)

- **Permanent fix.** Distinguish delivered, initiation accepted and verified restart. Persist a durable command correlation and pre-operation boot marker before invoking the adapter. Report adapter failures explicitly. Initiation may be acknowledged after Windows accepts the request. Only report verified completion after an authenticated report from the expected device with correlated fresh boot evidence. Set a verification deadline and truthful unverified outcome. Make transitions atomic and retries idempotent. Version the contract and preserve ordinary Android and older Windows command flows.
- **Dependencies.** GAP-26 for issuance. Shared state and capability framework used by GAP-17 and optionally GAP-23. Keep the existing wipe gate separate.
- **Automated.** OS adapter failure/acceptance, marker persistence failure, same-boot reconnect, valid post-boot evidence, duplicate/late result, stale/future/foreign evidence, timeouts, interrupted result delivery and old Agent/Android compatibility. Assert UI status, timestamps and audit transitions.
- **Native.** With permission on a VM, correlate initiation and completion with Windows system event and new boot time. Test a cancelled/failed restart and loss of network during reboot. Capture both system and dashboard evidence.
- **Accept and roll back.** Completion is never shown until correlated boot evidence arrives. Legacy results are explicitly unverified for restart. Disable issuance during rollback, reconcile outstanding rows as appropriate and preserve history. Never rewrite a pending or unverified result to success.

## GAP-17 — Wipe result precedes wipe

**Critical.** Wipe can be recorded complete although the device may still hold data. The Agent submits success before the WMI action and the existing mock explicitly checks that order. Confirmation, TTL and feature switches are independent safeguards. [Agent handler](../../../agent-node/commands.js#L168) · [Feature flags](../../../config/monitoring.php#L19) · [Issuance guards](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L31) · [Order asserted by fixture](../../../agent-node/test_wipe_and_app_deploy.js#L59)

- **Permanent fix.** Keep Windows wipe disabled. Align the disabled implementation with the GAP-16 versioned state model. If a later release explicitly authorizes a supported device class, distinguish delivery, observed initiation and externally verified completion. A disappearing Agent or an accepted WMI call alone leaves the final outcome unverified. Record independent authorized evidence, or keep verified completion unavailable on environments without such evidence. Preserve explicit authorization, confirmation, supported editions/capability checks, single dispatch, expiration and audit.
- **Dependencies.** GAP-26 and GAP-16. Native wipe is a separate authorization and feature release, outside the initial remediation.
- **Automated.** Default-disabled behavior at server and Agent, role/confirmation/TTL/capability guards, WMI mock failure and acceptance, idempotency and secondary evidence rules, timeout, older Agent denial for new semantics and Android guard regressions.
- **Native.** Initial release only verifies disabled controls and denial on an isolated Windows VM. Any future wipe acceptance requires its own explicit approval and sacrificial target, an independently observed reset and reconciliation with the command ID. The working machine and existing devices are excluded.
- **Accept and roll back.** The initial release continues to reject Windows wipe. Any separately approved later release preserves honest outcomes and verified closure. Rollback disables issuance, honors future denials and records actions already accepted as pending or unverified. Lab recovery uses the sacrificial checkpoint and matching staging snapshot. There is no assumption that an accepted OS wipe can be cancelled.

## GAP-18 — Legacy URL rules write at registry-key scope

**High.** Legacy Chrome/Edge URL and private-mode enforcement can overwrite separately managed registry data or leave partial configuration. The legacy adapter deletes the whole URLBlocklist key before rebuilding values. Its ownership model does not cover individual URL values or the private-mode scalar. The Website Management adapter has its own policy writer and applied state. [Legacy operations](../../../agent-node/policy_manager.js#L11) · [Adapter execution](../../../agent-node/policy_manager.js#L58) · [Website registry adapter](../../../agent-node/website_policy_registry.js#L6) · [Combined Agent sync](../../../agent-node/agent.js#L929)

- **Permanent fix.** Use a shared, explicit writer boundary for overlapping Chrome/Edge surfaces. Reconcile only verifiably owned values. Record value type, original value, last applied value, ownership and policy revision in protected durable state. Define precedence between existing enterprise-managed values, Website Management and legacy profiles. Read back changes, preserve external drift, surface conflicts and retry interrupted writes. For legacy entries with uncertain provenance, require migration review. Do not infer ownership from matching rule text alone.
- **Dependencies.** Completes before GAP-19 withdrawal. GAP-20 scope messages should reflect the resulting capabilities. Can be developed alongside the command work.
- **Automated.** Registry adapter fixtures for externally managed values and scalar settings, collisions, partial writes, crash recovery, multiple policy writers, drift, stale revision and uncertain legacy ownership. Verify truthful partial status.
- **Native.** On an approved VM, baseline Chrome and Edge policy state. Exercise approved rules, unrelated enterprise rules, private mode, policy conflicts, Agent restart and independent browser outcome.
- **Accept and roll back.** Unrelated registry state survives all apply/remove/error paths and UI readback reports conflicts. Stop new policy updates and restore only confidently managed values from the protected journal. Quarantine uncertain drift for operator review. Do not revert to a whole-key-deletion writer on managed devices.

## GAP-19 — Legacy policy has no removal or rollback execution path

**High.** A deleted or unassigned legacy profile can leave browser controls on a device, and there is no explicit rollback operation. Laravel deletes the record and heartbeat returns the current effective policy. A null policy does not cause the Agent to reconcile legacy values. [Delete flow](../../../app/Http/Controllers/Admin/PolicyProfileController.php#L126) · [Effective policy](../../../app/Models/PolicyProfile.php#L46) · [Heartbeat payload](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L583) · [Agent application gate](../../../agent-node/agent.js#L929) · [Routes](../../../routes/web.php#L146)

- **Permanent fix.** Publish immutable policy revisions and explicit desired states for assignment, fallback and withdrawal. Recompute each affected device's effective policy and send a versioned neutral state when no legacy policy remains. Rollback republishes a known prior revision under a new monotonic version. Require acknowledgement/readback and keep offline work pending. Initially mark old Agents as unable to confirm withdrawal. Gate versioned behavior on the new Agent and GAP-18 ownership state.
- **Dependencies.** GAP-18 before enabling withdrawal, GAP-26 for authorized mutations and visibility. Keep independent Website Management cleanup working.
- **Automated.** Direct and inherited assignment, overlapping assignments, delete/fallback, withdraw, republish, offline/reconnect, out-of-order/replayed revisions, legacy Agents, Desktop/Android route compatibility and preservation of externally managed values.
- **Native.** Apply, change, unassign and roll back approved test rules while on- and offline. Reboot between phases. Verify Chrome/Edge behavior, registry ownership, fallback rules and dashboard acknowledgement. Observe pending status for a deliberately disconnected fixture.
- **Accept and roll back.** Withdrawal clears only managed state, a previous policy is restored through a new revision, and stale acknowledgements never claim compliance. Stop publication if needed, reconcile a known-good neutral or prior revision, verify readback and retain revision history. Recovery must keep a capable Agent available for cleanup.

## GAP-22 — Windows inventory refresh is scheduled only

**Medium.** Catalog and device inventory can disagree after app changes. The scanner runs at startup and on a 30-minute timer. It treats no results as no submission, which collapses valid empty and failed scan outcomes. Management commands do not enqueue a refresh. [Scanner](../../../agent-node/app_scanner.js#L11) · [Scheduling](../../../agent-node/app_scanner.js#L50) · [Inventory request](../../../app/Http/Requests/Api/SyncApplicationsRequest.php#L29) · [Inventory API](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L916) · [App commands](../../../agent-node/commands.js#L193)

- **Permanent fix.** Add one coalesced scanner path for startup, periodic, scoped on-demand and managed app post-change triggers. Capture successful-empty, successful-populated, incomplete and failed states separately. Version the ingestion contract and replace inventory only after a valid complete scan in its declared scope. Record the server receipt time of the last accepted scan and expose pending, failed, offline, and stale states. Rate-limit and deduplicate refresh, define expiry and retry, and preserve existing Android inventory and Windows periodic clients. Validate machine and eligible interactive-user inventory scope explicitly.
- **Dependencies.** GAP-26 for authorized refresh. Provides fresh scan/readback inputs for GAP-23.
- **Automated.** Empty result clears only the authoritative scope, failures preserve last accepted data/time, no fake freshness, bounded retry, simultaneous triggers, initial and periodic behavior, offline expiry, old clients and foreign-scope request denial.
- **Native.** Compare Apps & Features and relevant machine/user inventory with the dashboard before and after authorized MSI/EXE installs and removal, on-demand refresh, reconnect and scanner failure. Capture status and ages from both ends.
- **Accept and roll back.** All supported scan paths reflect real inventory, and each online request becomes complete or reports an actionable status. Disable on-demand and post-change hooks if necessary, keep periodic ingestion and retain last accepted timestamps. Older clients continue with their documented coverage.

## GAP-23 — App operation status lacks identity readback

**High.** Installer completion is used as app success without proving product identity, version or removal. The Agent verifies SHA-256 and Authenticode for the downloaded installer, then trusts the installer/uninstaller exit. There is no complete dedicated Windows update lifecycle. [Deployment and identity checks](../../../agent-node/app_deployer.js#L78) · [Installer command result](../../../agent-node/commands.js#L193) · [Catalog fields](../../../app/Http/Controllers/Admin/ManagedAppController.php#L22) · [Command payload](../../../app/Http/Controllers/Admin/DeviceCommandController.php#L94)

- **Permanent fix.** Store authoritative catalog identity for each supported installer family and scope. Preserve transport, checksum, signature and protected Agent guards. Record installer acceptance separately, then verify the expected product/version or absence using trusted OS registration and targeted fresh inventory. Handle reboot-required, previous version, falling short of the requested target, partial discovery, unsupported uninstall identity and timeout. If managed update is approved as in-scope, model expected source/target and downgrade rules. Only support package families and identities that can be verified.
- **Dependencies.** GAP-22 readback, GAP-26 catalog/command access and compatible GAP-16 state conventions. Avoid coupling Windows evidence to Android APK deployment.
- **Automated.** Corrupted or unsigned installer, conflicting catalog identity/version, executable exits 0 without product change, reboot-required cases, stale readback, already-installed/current version, failed or incompatible uninstall, interrupted download, signer and checksum regression, and protected Agent removal denial.
- **Native.** Use approved signed MSI/EXE fixtures under the actual service identity, including machine and supported user scopes, installer exit 0 without product change, reboot-required cases and approved uninstall tooling. Compare native product identity with dashboard and audit.
- **Accept and roll back.** Verified status requires the exact intended postcondition. Provide approved previous catalog packages and an application-specific recovery or staging snapshot. Pause new operations and reconcile jobs on rollback. Never reclassify an installer exit by itself as verified.

## GAP-20 — Browser coverage and Windows access observations

**Medium.** Windows enforcement and reporting claims can exceed the supported browser and data sources. The Windows adapter has Chrome and Edge registry providers. Website Policy sync takes Windows registry compliance, but acceptance of access observations is Android-gated. Windows Chrome extension events use a separate browser-activity intake. [Windows providers](../../../agent-node/website_policy_registry.js#L6) · [Sync and Android observation gate](../../../app/Http/Controllers/Api/WebsitePolicyController.php#L14) · [Browser event routes](../../../routes/api.php#L31) · [Website compliance/access exports](../../../app/Http/Controllers/Admin/WebsitePolicyController.php#L142)

- **Permanent fix.** Publish supported browser coverage and observed data scope in the UI, exports and release documentation. Show registry compliance separately from browser events and mark unsupported or unobserved platforms explicitly. Consider a Windows access-observation feature only if approved and supported by an authorized source that really reports decisions. Require privacy, authorization and retention review. Chrome visits are insufficient evidence of website policy decisions.
- **Dependencies.** GAP-18/19 define legacy and current browser behavior. GAP-26 for any new observation access. Coordinate copy with GAP-27.
- **Automated.** Fixture Chrome and Edge capability handling, unsupported-version states, Windows status versus Android observation rows and CSVs, tenant and token checks, and Chrome opt-in browser-event isolation.
- **Native.** Test managed publication and settings on the agreed Chrome/Edge versions using harmless staging URLs. Check registry and browser policy pages, browser behavior and extension event scope. Record unsupported browser scope.
- **Accept and roll back.** UI and exports identify supported browser and data source. They never imply Windows has unified access observations or system-wide coverage. Revert or disable new observation collection independently if introduced later. Retain accurate support disclosures and previously authorized data restrictions.

## GAP-21 — Windows device absent from Remote Sessions device selector

**Medium.** Operators cannot select Windows devices in the legacy remote-session report, affecting filtered HTML and CSV. The report builds the filter list from Android devices. The RemoteSession data query itself has no equivalent platform exclusion. The dedicated RustDesk invitation flow has a distinct data lifecycle. [Selector and shared query](../../../app/Http/Controllers/Admin/ReportController.php#L363) · [Report Blade](../../../resources/views/admin/reports/remote-sessions.blade.php#L22) · [Device session history](../../../app/Http/Controllers/Admin/DeviceController.php#L316) · [Legacy lifecycle test](../../../tests/Feature/RemoteSessionTest.php#L70)

- **Permanent fix.** Derive filter eligibility from authorized report scope and relevant legacy session device identities. Apply the same authorized base to rows, pagination, filter options and exports. Label the legacy report clearly and provide an accurate link or explanatory label for invitation-based activity.
- **Dependencies.** GAP-26 for scoped option lists and history. Can run in parallel with GAP-20 and GAP-27.
- **Automated.** Mixed platform fixtures and both remote workflows. Check Windows options, same filter results in HTML and CSV, time and status filters, orphaned or reassigned devices per retention policy, and no unauthorized options or rows.
- **Native.** If legacy mode remains supported, use a consented Windows staging session and confirm its final state matches the scoped report and CSV. Compare with a separately approved invitation flow to confirm the labels.
- **Accept and roll back.** Authorized Windows sessions can be selected and have consistent results and CSV. Roll back the added selector or reporting presentation behind its scope while retaining authorization and historical rows.

## GAP-27 — Chrome activity report uses Android-oriented labels

**Low.** The Windows device links to Chrome Activity, then opens a page labeled Work Browser & Shared Downloads with Android-oriented tabs. The view chooses some setup instructions by platform but the shared heading, tabs and empty state are unconditional. [Windows link](../../../resources/views/admin/devices/show.blade.php#L782) · [Shared heading and Windows setup](../../../resources/views/admin/devices/browser.blade.php#L1) · [Tabs](../../../resources/views/admin/devices/browser.blade.php#L78) · [Screenshot](screenshots/21-browser-activity.png)

- **Permanent fix.** Use platform-specific heading, visits/download labels, source filters and empty states driven by the actual event sources. Keep token issuance/revocation and ingestion eligibility unchanged. Align copy with GAP-20.
- **Dependencies.** GAP-20 reporting language. No dependency for the basic heading correction.
- **Automated.** Browser assertions for both platforms, empty and populated visit/download states, filter and pagination parity, correct event source badges, token lifecycle and sanitized screenshots.
- **Native.** Generate a harmless test visit and completed download in the authorized Chrome extension profile. Verify both have accurate Windows labels and no Android-only actions.
- **Accept and roll back.** Correct platform terminology on both platforms with unchanged data and permissions. Revert the presentation layer only if needed. No data correction or Agent downgrade is required for the label fix.

## GAP-24 — Windows CPU utilization absent

**Low.** A CPU metric cannot be claimed today. The heartbeat collector pulls OS, system, RAM, battery and filesystem data. No CPU sample or corresponding scoped dashboard telemetry contract exists. [Agent telemetry](../../../agent-node/sysinfo.js#L50) · [Heartbeat intake](../../../app/Http/Controllers/Api/DeviceEnrollmentController.php#L370) · [Live dashboard response](../../../app/Http/Controllers/Admin/DeviceController.php#L212)

- **Permanent fix if approved.** Add a versioned optional CPU utilization sample with units, sampling window, collection error state and source timestamp. Define logical core count separately if requested. Bound collection/reporting overhead and avoid retaining detailed history unless approved. Keep CPU load monitoring optional at launch.
- **Dependencies.** GAP-26 for telemetry visibility. No dependency on inventory or command-state changes.
- **Automated.** Valid, unavailable, out-of-range and stale telemetry, old Agent null values, units and chart/display logic, heartbeat compatibility and performance budget.
- **Native.** Compare relative idle and reproducible test load against Windows Performance Monitor over the same sample window. Record host/VM context, overhead and recovery to idle.
- **Accept and roll back.** Meet an approved tolerance and overhead budget, with unavailable clearly displayed. Disable collection and presentation independently if needed and preserve schema and existing telemetry.

## GAP-25 — Requested Windows hardening and control features absent

**Medium.** Several audited capability families lack a Windows implementation. The command allowlist and handlers intentionally contain specific management actions. Legacy profile validation and the browser writers do not provide general Windows hardening or the other requested workflows. The gap groups product-scope omissions and does not establish that every omission is a release requirement. [Command validation](../../../app/Http/Requests/Admin/IssueDeviceCommandRequest.php#L17) · [Legacy profile settings](../../../app/Http/Controllers/Admin/PolicyProfileController.php#L144) · [Windows Agent command dispatcher](../../../agent-node/commands.js#L124) · [Reports](../../../routes/web.php#L153)

- **Permanent fix.** Approve the initial Windows release scope and show unavailable capabilities accurately. For every requested expansion, approve its intended outcomes, edition support, permissions, application/endpoint isolation, recovery and retention as a separate change. Prefer narrow, auditable management actions over an unrestricted remote command runner. Review any capture, location or activity data collection with consent and retention requirements.
- **Dependencies.** GAP-26 for new privileged actions. Reuse the GAP-16 state model for supported asynchronous operations and the GAP-18/19 recovery patterns where relevant. No additional control is an automatic dependency for the 12-gap corrective release.
- **Automated.** Current platform/capability checks and unsupported UI remain accurate. For any approved addition, require edition/capability/role gates, input validation, authorized execution, denial tests, conflict/expiry and rollback reporting regressions.
- **Native.** Confirm excluded features do not appear as available. For each later approved control, run a separately authorized disposable lab test covering standard/admin users, edition differences, reboot, offline behavior, failure recovery and restoration. Capture independent Windows and dashboard proof for each approved workflow.
- **Accept and roll back.** Approve the scope table below and avoid claiming the excluded controls. Any enabled control has a tested restoration path before pilot. On rollback, stop issuance, remove only attributable policy through the supported path and verify restoration via console or checkpoint.

## Decision on the 15 unimplemented feature groups

**Required remediation** completes an existing workflow. **Conditional requirement** can block a release tier only if the capability is an approved commitment. **Optional enhancement** needs a separate product decision. The audit request to examine a feature is evidence of interest and does not establish contractual scope.

| ID | Group | Proposed treatment and reason |
|---|---|---|
| WIN-21 | CPU utilization and core telemetry | Optional enhancement. The monitoring product can accurately describe its existing RAM, disk and battery data. Promote CPU to a requirement only if the Windows telemetry contract promises it. GAP-24. |
| WIN-24 | On-demand and post-change inventory refresh | Required remediation for reliable app inventory and deployment reconciliation. GAP-22 before GAP-23. |
| WIN-26 | All running processes and process control | Optional enhancement. Foreground tracking is an existing separate feature. Assess process enumeration and process control independently. |
| WIN-29 | Windows location tracking | Optional enhancement. Static placement is available. Require explicit privacy and location-source approval for live position data. |
| WIN-36 | Standalone shutdown | Optional enhancement. Native restart is a separate function. Shutdown would require approved offline semantics and console recovery. |
| WIN-38 | Arbitrary shell runner | Optional and recommended out of scope. Meet individual operational needs with named, validated and auditable actions. |
| WIN-44 | App block/unblock and executable lists | Conditional enterprise application-control requirement. Required for an application-control claim. Existing installation and uninstall remain distinct. |
| WIN-47 | Standalone screenshot and recording | Optional and privacy-gated. Existing consented live screen viewing is a distinct feature. |
| WIN-53 | USB and removable media restrictions | Conditional Windows hardening requirement. Required only for a tier promising removable-media controls. |
| WIN-54 | Settings, Control Panel, Task Manager and shell restrictions | Conditional Windows hardening requirement. Approve each restriction independently with recovery and edition support. |
| WIN-55 | Password and screen-lock policies, Windows Update and kiosk | Conditional security/managed-device tier. Break these into separate requirements if approved. The existing lock overlay does not establish an OS screen-lock policy claim. |
| WIN-62 | Other browsers and system-wide URL enforcement | Conditional coverage requirement. Explicitly limit the current scope to the supported Chrome/Edge policy providers. GAP-20. |
| WIN-66 | Managed browser access observation on Windows | Conditional compliance/reporting requirement. Windows registry readback and optional Chrome events provide different evidence. GAP-20. |
| WIN-67 | Download prevention and file-transfer control | Conditional data-protection requirement. Completed download reporting does not establish prevention. |
| WIN-74 | External alert delivery and standalone Windows compliance | Split decision. External delivery is an optional integration. Windows-wide compliance is conditional on the approved governance tier. Current dashboard alerts and website compliance continue as existing scope. |

**Approval requested for later implementation.** Confirm the global-versus-tenant admin model, first-release capability scope and lab availability. Assign owners for signatures and staging, security and policy, and the manual acceptance evidence. Approve any features from the conditional list individually. Native wipe remains excluded from initial release acceptance and needs a separate decision.

## Audit references

- [Feature inventory](WINDOWS_COMPLETE_FEATURE_INVENTORY.md)
- [End-to-end test report](WINDOWS_END_TO_END_TEST_REPORT.md)
- [Feature verification matrix](WINDOWS_FEATURE_VERIFICATION_MATRIX.md)
- [Gap register](WINDOWS_GAP_ANALYSIS_REPORT.md)
- [Security and reliability report](WINDOWS_SECURITY_AND_RELIABILITY_REPORT.md)
- [Regression results and screenshots](WINDOWS_REGRESSION_TEST_RESULTS.md)
- [Production readiness report](WINDOWS_PRODUCTION_READINESS_REPORT.md)
