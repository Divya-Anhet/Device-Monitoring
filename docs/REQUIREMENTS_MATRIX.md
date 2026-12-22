# Requirements Matrix

Status legend: **Done** | **Partial** | **Missing**

## 1. Platforms
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Windows Agent (LocalSystem service + user-session helper) | Done | `agent-node/service/DeviceAgentService.cs`, `agent-node/agent.js`, `agent-node/session_helper_agent.js`, `agent-node/ipc_bridge.js` | `agent-node/test_phase1_secrets_service.js`, `agent-node/test_phase2_ipc_helper.js` |
| Windows Installer (Admin, Program Files, ProgramData ACLs, Migration) | Done | `agent-node/installer/DeviceAgent.iss`, `agent-node/installer/build-installer.ps1`, `agent-node/installer/migrate-legacy-agent.ps1` | `agent-node/test_phase3_migration_uninstall.js` |
| Android Agent (Device Owner, targetSdk 34) | Done | `android-agent/app/build.gradle.kts`, `android-agent/app/src/main/java/com/company/deviceagent/` | `android-agent/app/src/test/java/com/company/deviceagent/` |
| Chrome Extension (Activity & Downloads) | Done | `chrome-extension/manifest.json`, `chrome-extension/worker.js`, `app/Http/Controllers/Api/BrowserActivityController.php` | `tests/Feature/DeviceBrowserActivityTest.php` |
| macOS / Linux Agents | Missing | — | — |

## 2. Dashboard
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Total / Online / Offline / Locked / Unlocked Device Widgets | Done | `app/Http/Controllers/Admin/DashboardController.php`, `resources/views/admin/dashboard.blade.php` | `tests/Feature/ReportingAndHardeningTest.php`, `tests/Feature/AdminLockUnlockRestartTest.php` |
| Recent Activity Widget | Done | `app/Http/Controllers/Admin/DashboardController.php`, `resources/views/admin/dashboard.blade.php` | `tests/Feature/ReportingAndHardeningTest.php` |
| Security & Tamper Alerts Widget | Done | `app/Http/Controllers/Admin/DashboardController.php`, `app/Models/SecurityAlert.php` | `tests/Feature/Phase2FeaturesTest.php`, `tests/Feature/ReportingAndHardeningTest.php` |
| Zone / Location / Status Filtering | Done | `app/Http/Controllers/Admin/DashboardController.php`, `app/Http/Controllers/Admin/PlacementMasterController.php` | `tests/Feature/PlacementMasterTest.php` |

## 3. Device Management
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Provisioning & One-Time Token Enrollment | Done | `app/Http/Controllers/Admin/DeviceController.php`, `app/Http/Controllers/Api/DeviceEnrollmentController.php` | `tests/Feature/DeviceEnrollmentTest.php` |
| Enrollment Reset & Reassignment | Done | `app/Http/Controllers/Admin/DeviceController.php`, `app/Models/DeviceAssignment.php` | `tests/Feature/DeviceResetAndOfflineFlagTest.php`, `tests/Feature/DeviceManagementTest.php` |
| Hardware Telemetry (Battery, RAM, Storage, OS, Model) | Done | `agent-node/sysinfo.js`, `android-agent/.../SysInfo.kt`, `app/Http/Controllers/Api/DeviceEnrollmentController.php` | `tests/Feature/AndroidGapsTest.php`, `tests/Feature/DeviceEnrollmentTest.php` |
| Installed Applications Inventory | Done | `agent-node/app_scanner.js`, `android-agent/.../AppInventory.kt`, `app/Models/DeviceInstalledApplication.php` | `tests/Feature/DeviceManagementTest.php` |
| Online / Offline Status Detection | Done | `routes/console.php` (`monitoring:detect-offline-devices`), `app/Models/DeviceStatusLog.php` | `tests/Feature/Phase1FeaturesTest.php`, `tests/Feature/AndroidSupportTest.php` |

## 4. Activity Monitoring
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Active Window & App Usage Tracking (Windows & Android) | Done | `agent-node/window_tracker.js`, `agent-node/session_helper_agent.js`, `android-agent/.../UsageCollector.kt` | `agent-node/test_activity_resilience.js`, `tests/Feature/Phase3FeaturesTest.php` |
| Login / Logout / Lock / Unlock Events | Done | `agent-node/session_monitor.js`, `android-agent/.../ScreenTimeCollector.kt`, `android-agent/.../Events.kt` | `tests/Feature/Phase1FeaturesTest.php`, `android-agent/.../AndroidCollectorsTest.kt` |
| Idle Time (Windows) & Screen-On Time (Android) | Done | `agent-node/session_monitor.js`, `android-agent/.../ScreenTimeCollector.kt` | `android-agent/.../AndroidCollectorsTest.kt`, `tests/Feature/AndroidGapsTest.php` |
| Browser History / Download Tracking | Done | `chrome-extension/worker.js`, `android-agent/.../WorkBrowserActivity.kt`, `app/Http/Controllers/Api/BrowserActivityController.php` | `tests/Feature/DeviceBrowserActivityTest.php`, `tests/Feature/MobileBrowserActivityTest.php` |
| Opt-In Android Location & Retention | Done | `android-agent/.../LocationCollector.kt`, `app/Models/DeviceLocation.php`, `routes/console.php` | `tests/Feature/AndroidGapsTest.php`, `android-agent/.../AndroidCollectorsTest.kt` |

## 5. Remote Management
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Lock & Unlock (Online + Offline HMAC Challenge-Response) | Done | `app/Http/Controllers/Admin/DeviceCommandController.php`, `agent-node/lock_manager.js`, `android-agent/.../LockController.kt` | `tests/Feature/AdminLockUnlockRestartTest.php`, `tests/Feature/OfflineUnlockTest.php`, `agent-node/test_lock_manager.js` |
| Remote Restart | Done | `app/Http/Controllers/Admin/DeviceCommandController.php`, `agent-node/commands.js`, `android-agent/.../CommandHandler.kt` | `tests/Feature/AdminLockUnlockRestartTest.php`, `tests/Feature/AndroidSupportTest.php` |
| Remote Wipe (TTL, Password/Name Confirmation, Device Owner / MDM) | Done | `app/Http/Controllers/Admin/DeviceCommandController.php`, `agent-node/commands.js`, `android-agent/.../CommandHandler.kt` | `tests/Feature/WipeAndManagedAppTest.php`, `agent-node/test_wipe_and_app_deploy.js` |
| Managed App Deployment (Catalog, SHA-256/Signature, Install/Uninstall) | Done | `app/Http/Controllers/Admin/ManagedAppController.php`, `agent-node/app_deployer.js`, `android-agent/.../AppDeployer.kt` | `tests/Feature/WipeAndManagedAppTest.php`, `agent-node/test_wipe_and_app_deploy.js` |
| Policy Profiles & Website Blocking (Chrome/Edge/Android) | Done | `app/Http/Controllers/Admin/PolicyProfileController.php`, `agent-node/policy_manager.js`, `android-agent/.../PolicyManager.kt` | `tests/Feature/PolicyProfileTest.php`, `agent-node/test_policy_manager.js`, `android-agent/.../PolicyManagerTest.kt` |

## 6. Remote Support
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Consent-Based Screen Viewing (Windows & Android) | Done | `app/Http/Controllers/Admin/ScreenSessionController.php`, `agent-node/screen_manager.js`, `android-agent/.../ScreenShareService.kt` | `tests/Feature/ScreenViewingTest.php`, `agent-node/test_screen_manager.js` |
| RustDesk Remote Control / Support Handoff | Done | `app/Http/Controllers/Admin/RemoteSessionController.php`, `app/Http/Controllers/Admin/RemoteSupportController.php`, `agent-node/rustdesk_manager.js`, `android-agent/.../RemoteApprovalActivity.kt` | `tests/Feature/RemoteSessionTest.php`, `tests/Feature/RemoteSupportTest.php` |

## 7. Employee Management
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Employee CRUD, Active/Inactive Toggle, Device Assignment | Done | `app/Http/Controllers/Admin/EmployeeController.php`, `resources/views/admin/employees/` | `tests/Feature/EmployeeManagementTest.php` |

## 8. Reports
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| Device-Wise Activity Report (Date Filter + CSV) | Done | `app/Http/Controllers/Admin/ReportController.php` (`deviceActivity`), `resources/views/admin/reports/device-activity.blade.php` | `tests/Feature/ReportingAndHardeningTest.php` |
| Employee-Wise Activity Report (Date Filter + CSV) | Done | `app/Http/Controllers/Admin/ReportController.php` (`employeeActivity`), `resources/views/admin/reports/employee-activity.blade.php` | `tests/Feature/ReportingAndHardeningTest.php` |
| Application Usage Report (Date Filter + CSV) | Done | `app/Http/Controllers/Admin/ReportController.php` (`appUsage`) | `tests/Feature/Phase3FeaturesTest.php`, `tests/Feature/ReportingAndHardeningTest.php` |
| Screen Time Report (Date Filter + CSV) | Done | `app/Http/Controllers/Admin/ReportController.php` (`screenTime`), `resources/views/admin/reports/screen-time.blade.php` | `tests/Feature/ReportingAndHardeningTest.php` |
| Login/Logout, Online/Offline, Command History, Audit Logs (CSV) | Done | `app/Http/Controllers/Admin/ReportController.php`, `app/Http/Controllers/Admin/AuditLogController.php` | `tests/Feature/ReportingAndHardeningTest.php`, `tests/Feature/AuditLogDisplayTest.php` |

## 9. Technical Considerations
| Requirement | Status | Implementation Paths | Automated Test Coverage |
|---|---|---|---|
| HTTPS Enforcement, HSTS, Security Headers | Done | `app/Providers/AppServiceProvider.php`, `app/Http/Middleware/SecurityHeadersMiddleware.php`, `.env.example` | `tests/Feature/ReportingAndHardeningTest.php` |
| Admin Auth, Login Rate Limit/Lockout, Optional TOTP 2FA | Done | `app/Http/Controllers/Admin/AuthController.php`, `app/Http/Requests/Admin/LoginRequest.php`, `app/Services/TotpService.php` | `tests/Feature/AdminAuthTest.php`, `tests/Feature/ReportingAndHardeningTest.php` |
| Route Authorization (`auth` + `admin` on all admin routes) | Done | `routes/web.php`, `app/Http/Middleware/EnsureIsSuperAdmin.php` | `tests/Feature/ReportingAndHardeningTest.php` |
| Transparency (Tray Icon, Policy File, Consent Records) | Done | `agent-node/tray_icon.ps1`, `agent-node/MONITORING_POLICY.txt`, `app/Models/DeviceConsent.php` | `agent-node/test_phase3_migration_uninstall.js`, `tests/Feature/DeviceEnrollmentTest.php` |
| WebSockets / Redis Queue | Missing (by design) | Uses 5s HTTP polling + `database` queue (`config/queue.php`, `.env.example`) | — |
