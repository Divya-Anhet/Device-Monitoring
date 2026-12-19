# Device Monitoring — Android Agent Documentation

Documentation for the Phase A Android (`com.company.deviceagent`) monitoring agent and its Laravel 12 backend integration.

> **Current Project Status:**
> - **Provisioning Mode (Demo):** Manual APK install with **Device Admin** (`force-lock`). Factory-reset QR provisioning is implemented in the backend but currently hidden behind `ANDROID_SHOW_PROVISIONING_QR=false`.
> - **Restart Command:** **TBD (pending Task A)** — graceful handling for non-Device-Owner tablets is in progress.
> - **Screen Viewing (`MediaProjection`):** Available with employee approval for each session. The device shows an ongoing notification with a stop action.

---

## Documents

1. **[Technical Specification](TECHNICAL_SPECIFICATION.md)**
   Architecture, supported SDKs/libraries, file-by-file module inventory, manifest permissions/components, REST API contract, database columns, configuration keys, lock modes, security model, and known limitations.
2. **[System Workflows](WORKFLOW.md)**
   Non-technical flowcharts and sequence diagrams covering enrollment, heartbeat/command polling, lock/unlock, restart (**TBD pending Task A**), activity tracking, offline/keepalive recovery, and boot persistence.
3. **[Setup & Deployment Guide](SETUP_AND_DEPLOYMENT.md)**
   APK build steps, `.env` configuration, provisioning modes comparison (QR Device Owner vs manual Device Admin vs ADB), manual permissions checklist, and Honor MagicOS battery setup.
4. **[Test Report](TEST_REPORT.md)**
   Automated PHPUnit results (`96 passed, 724 assertions`) and live Honor tablet (`HEY2_W09`, Android 14) verification status (`Pass` / `Fail` / `Not tested`).
5. **[Troubleshooting Guide](TROUBLESHOOTING.md)**
   Practical fixes for ADB detection, PowerShell path rules, Device Owner account restriction, Honor background killing, Usage Access, overlay lock bypass, stuck screen sessions, `Locked` badge state, and restart investigation.
6. **[Live Demo Script](DEMO_SCRIPT.md)**
   Step-by-step demonstration runbook with expected outcomes and talking points for manual APK (Device Admin) mode.
