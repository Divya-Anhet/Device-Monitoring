# Windows Service in-place upgrade

Build `20261231-enrollment1-upgrade`. Package version `1.0.5`. ZIP SHA-256 `7BE68DDAA004D122EF6CC98790B86EB7CC4735B60E660FF300F8DFCCEB9FC910`. Service executable SHA-256 `ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08`.

This is the in-place candidate for controlled QA. Fresh installs use the separate Setup EXE. The checksum and server-config prerequisite below are for the live-origin archive. For an isolated QA-origin archive, set the build ID, ZIP SHA-256 and corresponding paths to the values from that QA build, and verify the installed QA build_config.json before proceeding. Preserve the incident logs before stopping the original service and record the existing Device UID, installed executable hash, and last successful heartbeat. Apply the endpoint steps only during an authorized QA window.

The agent still uses the existing heartbeat and screen-session routes. The dashboard improvements and persisted first-frame timestamp require the companion Laravel changes and the additive first-frame migration. Coordinate that rollout through the server's existing deployment process. This runbook covers only the endpoint.

The ZIP includes the application, the compiled service, and a tested Windows x64 Node.js runtime and dependency tree. The commands below use the laptop's existing Node.js and dependencies after checking their recorded versions and loading the native module. They preserve the installed build-time server configuration after checking its SHA-256.

**Before stopping the service, confirm a recent successful heartbeat for the existing Device UID using your usual QA view.** The supplied agent clears local enrollment state on an HTTP 401. Exit 78 then stops the wrapper from relaunching the agent. A healthy pre-upgrade heartbeat reduces the chance of this outcome but cannot guarantee future authorization. The commands create a protected snapshot and leave the service stopped after copying so you can decide when to resume live operation. Keep the maintenance window open through verification or rollback.

## State and credentials to preserve

| Location | Contents |
| --- | --- |
| %ProgramData%\DeviceAgent\config.json | Device UID, enrollment and re-enrollment flags, saved server URL, command journal migration marker, and any legacy plaintext API token. |
| %ProgramData%\DeviceAgent\secrets.dpapi and device_secret.dpapi | Current and legacy credential blobs. The current blob contains the API token and offline-unlock device secret and grace period. DPAPI uses CurrentUser scope under LocalSystem. Keep the original machine, SYSTEM DPAPI profile and keys, service account, and ACLs. |
| %ProgramData%\DeviceAgent | Preserve the whole tree, including offline_unlock_queue.json, executed_commands.json, lock_state.json, unlock.signal, website-policy.json, agent.lock, logs and rotated logs, and any offline_queue.json or rejected_activities.json here. |
| C:\Program Files\DeviceAgent | Preserve offline_queue.json and rejected_activities.json, which the activity queue defaults to writing beside the application. Keep any legacy config.json, DPAPI blobs, command journal, lock and signal files, logs, screen_view_approval, and other local state. Keep build_config.json. |
| Existing per-user DeviceAgent folders and profiles | Preserve any legacy %LOCALAPPDATA%\DeviceAgent state, per-user DPAPI and profile data, and other previously used portable agent folders. |
| Chrome and Edge policy and extension storage | Preserve the HKLM/HKU browser policies, managed extension values server_url, device_uid, and browser_key, and each profile's extension-local credentials/settings and offline queue. Keep any existing RustDesk installation and profile. |
| Windows service and environment | Keep ImagePath, LocalSystem, Automatic startup, service permissions and recovery settings, watchdog definition, and any service/system DEVICE_MONITORING_SERVER_URL or SERVER_URL override. Server URL precedence is environment, saved config.json, installed build_config.json, then the code fallback. |

## 1. Stage and verify

Open elevated Windows PowerShell. Put the ZIP in your Downloads folder or set `$zip` to its actual path. Keep this PowerShell session open through the upgrade. The rollback block can also run from a fresh elevated session.

~~~powershell
$ErrorActionPreference = 'Stop'
$root = 'C:\Program Files\DeviceAgent'
$data = Join-Path $env:ProgramData 'DeviceAgent'
$name = 'DeviceMonitoringAgent'
$exe = Join-Path $root 'DeviceAgentService.exe'
$id = '20261231-enrollment1-upgrade'
$zip = Join-Path $env:USERPROFILE "Downloads\device-agent-$id-windows-x64-upgrade.zip"
$backup = "C:\Program Files\DeviceAgent-UpgradeBackup-$id"
$stage = Join-Path $backup 'stage'
$watchdog = 'DeviceMonitoringAgentWatchdog'
if ((Get-FileHash -LiteralPath $zip).Hash -ne '7BE68DDAA004D122EF6CC98790B86EB7CC4735B60E660FF300F8DFCCEB9FC910') { throw 'ZIP hash mismatch.' }
$svc = Get-CimInstance Win32_Service -Filter "Name='$name'"
if (!$svc -or $svc.PathName.Trim().Trim('"') -ne $exe -or
    $svc.StartName -ne 'LocalSystem' -or $svc.StartMode -ne 'Auto') {
    throw 'Unexpected service registration.'
}
$approvedBaselines = @(
    '0CA0CA110074DD1791AF37C52707BA17D9EBFF6DFE8C3E9E331DBF547961A852',
    'ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08'
)
if ((Get-FileHash -LiteralPath $exe).Hash -notin $approvedBaselines) { throw 'The installed service does not match an expected svc1 or svc4 baseline.' }
foreach ($dir in @($root, $data)) {
    if ((Get-Item -LiteralPath $dir).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw "Resolve the existing state location before proceeding: $dir"
    }
}
$cfg = Get-Content -LiteralPath (Join-Path $data 'config.json') -Raw | ConvertFrom-Json
if (!$cfg.device_uid -or !$cfg.enrolled -or $cfg.requires_reenrollment -or
    (!$cfg.api_token -and !(Test-Path -LiteralPath (Join-Path $data 'secrets.dpapi') -PathType Leaf))) {
    throw 'Existing enrollment prerequisites are missing or require review.'
}
$originalUid = $cfg.device_uid
Remove-Variable cfg
New-Item -ItemType Directory -Path $backup | Out-Null
& icacls.exe $backup '/inheritance:r' '/grant:r' '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F'
if ($LASTEXITCODE -ne 0) { throw 'Could not secure the backup folder.' }
Expand-Archive -LiteralPath $zip -DestinationPath $stage
$manifest = Get-Content -LiteralPath (Join-Path $stage 'upgrade-build.json') -Raw | ConvertFrom-Json
if ($manifest.build_id -ne $id -or $manifest.service_exe_sha256 -ne 'ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08') {
    throw 'Build identity mismatch.'
}
foreach ($file in $manifest.app_files) {
    if ((Get-FileHash -LiteralPath (Join-Path $stage $file.path)).Hash -ne $file.sha256) {
        throw "Payload hash mismatch: $($file.path)"
    }
}
if ((Get-FileHash -LiteralPath (Join-Path $root 'build_config.json')).Hash -ne
    (Get-FileHash -LiteralPath (Join-Path $stage 'build_config.json')).Hash) {
    throw 'The installed server build configuration differs. Review before continuing.'
}
$env:DEVICE_AGENT_STAGE_LOCK = Join-Path $stage 'package-lock.json'
Push-Location -LiteralPath $root
try {
@'
const assert = require("node:assert/strict");
const fs = require("node:fs");
const expected = JSON.parse(fs.readFileSync(process.env.DEVICE_AGENT_STAGE_LOCK)).packages;
const installed = require("./package-lock.json").packages;
assert.equal(process.platform, "win32");
assert.equal(process.arch, "x64");
assert.deepEqual(installed, expected);
for (const [name, pkg] of Object.entries(expected)) {
    if (!name) continue;
    const file = name + "/package.json";
    if (pkg.optional && !fs.existsSync(file)) continue;
    assert.equal(JSON.parse(fs.readFileSync(file)).version, pkg.version, name);
}
Promise.all([import("active-win"), import("systeminformation"), import("uuid"), import("dotenv")])
    .then(([aw, si, uuid, env]) => {
        assert.equal(typeof aw.activeWindow, "function");
        assert.equal(typeof si.default.osInfo, "function");
        assert.equal(typeof uuid.v4, "function");
        assert.equal(typeof env.default.parse, "function");
        console.log("Installed runtime and dependencies verified", process.version, process.arch);
    })
    .catch(error => { console.error(error); process.exitCode = 1; });
'@ | & (Join-Path $root 'node.exe') -
    if ($LASTEXITCODE -ne 0) { throw 'Installed runtime check failed.' }
} finally {
    Pop-Location
    Remove-Item Env:\DEVICE_AGENT_STAGE_LOCK
}
~~~

## 2. Stop, snapshot, and replace application files

Run this block after confirming the existing heartbeat. A successful service stop is required before copying. If the block throws after creating `backup-ready`, use rollback before starting the service. If it throws before that marker, the application files are still the old build. Investigate before resuming the previous service and watchdog.

~~~powershell
$task = Get-ScheduledTask | Where-Object { $_.TaskName -eq $watchdog -and $_.TaskPath -eq '\' }
$watchdogWasEnabled = [bool]($task -and $task.Settings.Enabled)
$watchdogWasEnabled | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $backup 'watchdog-enabled.json')
if ($watchdogWasEnabled) {
    $watchdogWasRunning = $task.State -eq 'Running'
    Disable-ScheduledTask -TaskName $watchdog -TaskPath '\' | Out-Null
    if ($watchdogWasRunning) {
        Stop-ScheduledTask -TaskName $watchdog -TaskPath '\'
    }
}
Stop-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(45))
$deadline = (Get-Date).AddSeconds(30)
do {
    $children = @(Get-CimInstance Win32_Process -Filter "Name='node.exe'" | Where-Object {
        $_.ExecutablePath -eq (Join-Path $root 'node.exe') -or
        ($_.CommandLine -and $_.CommandLine.IndexOf($root + '\', [StringComparison]::OrdinalIgnoreCase) -ge 0)
    })
    if ($children) { Start-Sleep -Seconds 1 }
} while ($children -and (Get-Date) -lt $deadline)
if ($children -or (Get-Service -Name $name).Status -ne 'Stopped') { throw 'Agent processes are still active.' }
& robocopy.exe $root (Join-Path $backup 'install-before') /E /COPY:DAT /DCOPY:DAT /XJ /R:2 /W:1 /NFL /NDL /NP
if ($LASTEXITCODE -ge 8) { throw 'Install snapshot failed.' }
& robocopy.exe $data (Join-Path $backup 'state-before') /E /COPY:DAT /DCOPY:DAT /XJ /R:2 /W:1 /NFL /NDL /NP
if ($LASTEXITCODE -ge 8) { throw 'State snapshot failed.' }
New-Item -ItemType File -Path (Join-Path $backup 'backup-ready') | Out-Null
$files = @($manifest.app_files | Where-Object { $_.path -ne 'build_config.json' })
foreach ($file in $files) {
    if ((Get-Service -Name $name).Status -ne 'Stopped') { throw 'Service restarted during maintenance.' }
    $target = Join-Path $root $file.path
    Copy-Item -LiteralPath (Join-Path $stage $file.path) -Destination $target -Force
    if ((Get-FileHash -LiteralPath $target).Hash -ne $file.sha256) {
        throw "Installed file hash mismatch: $($file.path)"
    }
}
Get-FileHash -LiteralPath $exe
~~~

## 3. Verify build identity and resume live operation

Use the verified ZIP manifest and the per-file checks in step 2 to identify the build. The bundled service executable is identical to svc4. Both releases report package version 1.0.5. The new wrapper also supervises the local Node event-loop pulse without changing the scheduled watchdog or service registration. If you need an absolute guarantee against runtime state cleanup, keep the service stopped. If existing authorization is healthy and you are ready to resume operation, run this block. Use fresh log entries and a fresh successful heartbeat for the original UID to confirm startup. A Running service can still have a stopped Node child.

~~~powershell
$startTime = Get-Date
Start-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Running', [TimeSpan]::FromSeconds(45))
$running = Get-CimInstance Win32_Service -Filter "Name='$name'"
if ((Get-Process -Id $running.ProcessId).Path -ne $exe) { throw 'Unexpected running service executable.' }
if ((Get-FileHash -LiteralPath $exe).Hash -ne 'ED186FD8DF61E0A726F1C589C177D409C9DE74767D2F8B20C6EE2F33F7113D08') { throw 'Unexpected running build.' }
Get-Content -LiteralPath (Join-Path $data 'service.log') -Tail 20
Get-Content -LiteralPath (Join-Path $data 'agent.log') -Tail 30
$current = Get-Content -LiteralPath (Join-Path $data 'config.json') -Raw | ConvertFrom-Json
if ($current.device_uid -ne $originalUid -or $current.requires_reenrollment) {
    throw 'Enrollment changed. Stop the service and investigate before making further changes.'
}
~~~

After confirming a heartbeat newer than `$startTime` for the original UID, restore the watchdog if it was enabled. If you see exit 78, an HTTP 401, or missing enrollment, run `Stop-Service -Name $name` and retain the snapshot. Avoid the wrapper's `--re-enroll` command and the installer or migration scripts. Normal successful operation can drain queues and update state. On the authorized dashboard, verify a fresh heartbeat, a changing frame after explicit consent, updated first and latest frame timestamps, and normal Current Activity. Stop viewing and confirm the employee banner disappears before trying a fresh denial session.

~~~powershell
if ($watchdogWasEnabled) { Enable-ScheduledTask -TaskName $watchdog -TaskPath '\' | Out-Null }
~~~

## 4. Roll back the application files

This works after a completed or partially copied upgrade once `backup-ready` exists. Rollback restores the original application files and removes package files that were absent before the upgrade. It leaves the live queues, credentials, configuration and DPAPI state in place. If a live 401 already changed state, file rollback alone cannot restore enrollment. Keep the service stopped pending review of the same-machine snapshot and authorization status.

~~~powershell
$ErrorActionPreference = 'Stop'
$root = 'C:\Program Files\DeviceAgent'
$backup = 'C:\Program Files\DeviceAgent-UpgradeBackup-20261231-enrollment1-upgrade'
$name = 'DeviceMonitoringAgent'
$watchdog = 'DeviceMonitoringAgentWatchdog'
if (!(Test-Path -LiteralPath (Join-Path $backup 'backup-ready') -PathType Leaf)) { throw 'Complete backup required.' }
$manifest = Get-Content -LiteralPath (Join-Path $backup 'stage\upgrade-build.json') -Raw | ConvertFrom-Json
$watchdogWasEnabled = Get-Content -LiteralPath (Join-Path $backup 'watchdog-enabled.json') -Raw | ConvertFrom-Json
$task = Get-ScheduledTask | Where-Object { $_.TaskName -eq $watchdog -and $_.TaskPath -eq '\' }
if ($task -and $task.Settings.Enabled) {
    $watchdogWasRunning = $task.State -eq 'Running'
    Disable-ScheduledTask -TaskName $watchdog -TaskPath '\' | Out-Null
    if ($watchdogWasRunning) {
        Stop-ScheduledTask -TaskName $watchdog -TaskPath '\'
    }
}
Stop-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(45))
foreach ($file in ($manifest.app_files | Where-Object path -NE 'build_config.json')) {
    if ((Get-Service -Name $name).Status -ne 'Stopped') { throw 'Service restarted during maintenance.' }
    $target = Join-Path $root $file.path
    $old = Join-Path (Join-Path $backup 'install-before') $file.path
    if (Test-Path -LiteralPath $old -PathType Leaf) {
        Copy-Item -LiteralPath $old -Destination $target -Force
        if ((Get-FileHash -LiteralPath $old).Hash -ne (Get-FileHash -LiteralPath $target).Hash) {
            throw "Restored file hash mismatch: $($file.path)"
        }
    } elseif (Test-Path -LiteralPath $target -PathType Leaf) {
        if ((Get-FileHash -LiteralPath $target).Hash -ne $file.sha256) {
            throw "Unexpected content in upgrade-added file: $($file.path)"
        }
        Remove-Item -LiteralPath $target
    }
}
Get-FileHash -LiteralPath (Join-Path $root 'DeviceAgentService.exe')
~~~

Once current enrollment is confirmed healthy, restart the old build and restore the previous watchdog state.

~~~powershell
Start-Service -Name $name
(Get-Service -Name $name).WaitForStatus('Running', [TimeSpan]::FromSeconds(45))
if ($watchdogWasEnabled) { Enable-ScheduledTask -TaskName $watchdog -TaskPath '\' | Out-Null }
~~~
