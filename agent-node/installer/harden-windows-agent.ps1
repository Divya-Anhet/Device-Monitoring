<#
.SYNOPSIS
    Hardens the Windows Device Monitoring Agent & enforces Chrome/Edge extension policies.
    Run ONCE as Administrator during device provisioning.
#>
param(
    [string]$InstallDir = "C:\Program Files\DeviceAgent",
    [string]$DataDir = "C:\ProgramData\DeviceAgent",
    [string]$NodeExe = "C:\Program Files\DeviceAgent\node.exe",
    [string]$ServerUrl = "https://monitor.araza.co.in",
    [string]$DeviceUid = "",
    [string]$BrowserKey = "",
    [string]$ChromeExtensionId = "kfhcmfhabhkpmoddeoliegffkkpaaomd",
    [string]$ExtensionUpdateUrl = "https://monitor.araza.co.in/downloads/extension-update.xml"
)

$ErrorActionPreference = "Stop"
$ServiceName = "DeviceMonitoringAgent"

Write-Host "1. Securing install directory ($InstallDir) and ProgramData ($DataDir) ACLs..."
if (Test-Path $InstallDir) {
    icacls.exe $InstallDir /inheritance:r | Out-Null
    icacls.exe $InstallDir /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" "Users:(OI)(CI)RX" | Out-Null
}
if (-not (Test-Path $DataDir)) {
    New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
}
icacls.exe $DataDir /inheritance:r | Out-Null
icacls.exe $DataDir /grant "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F" | Out-Null

Write-Host "2. Registering Windows Service under LocalSystem with recovery & query-only user ACL (no deny ACEs)..."
$serviceExe = Join-Path $InstallDir "DeviceAgentService.exe"
$binPath = if (Test-Path $serviceExe) { "`"$serviceExe`"" } else { "`"$NodeExe`" `"$InstallDir\agent.js`" --service" }
if (-not (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue)) {
    sc.exe create $ServiceName binPath= $binPath start= auto obj= LocalSystem DisplayName= "Company Device Monitoring Agent" | Out-Null
} else {
    sc.exe config $ServiceName binPath= $binPath start= auto obj= LocalSystem DisplayName= "Company Device Monitoring Agent" | Out-Null
}
sc.exe failure $ServiceName reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null
# Allow-only ACEs: SYSTEM & Administrators get full control; Interactive/Service/Users get query-only rights
sc.exe sdset $ServiceName "D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLOCRRC;;;IU)(A;;CCLCSWLOCRRC;;;SU)(A;;CCLCSWLOCRRC;;;BU)" | Out-Null
sc.exe start $ServiceName | Out-Null

Write-Host "3. Registering SYSTEM watchdog Scheduled Task..."
$watchdogCmd = "if (-not (Get-Service -Name '$ServiceName' -ErrorAction SilentlyContinue)) { sc.exe create $ServiceName binPath= '$binPath' start= auto obj= LocalSystem }; Start-Service -Name '$ServiceName' -ErrorAction SilentlyContinue"
$action = New-ScheduledTaskAction -Execute "powershell.exe" -Argument "-NoProfile -ExecutionPolicy Bypass -Command `"$watchdogCmd`""
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 5)
$principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName "DeviceMonitoringAgentWatchdog" -Action $action -Trigger $trigger -Principal $principal -Force | Out-Null

Write-Host "4. Applying Chrome & Edge Enterprise Extension Policies..."
$forcelistValue = "$ChromeExtensionId;$ExtensionUpdateUrl"
foreach ($browserPath in @(
    "HKLM:\SOFTWARE\Policies\Google\Chrome",
    "HKLM:\SOFTWARE\Policies\Microsoft\Edge"
)) {
    $forcePath = "$browserPath\ExtensionInstallForcelist"
    New-Item -Path $forcePath -Force | Out-Null
    Set-ItemProperty -Path $forcePath -Name "1" -Value $forcelistValue -Type String

    # Restrict Developer Tools / Extension Developer Mode
    Set-ItemProperty -Path $browserPath -Name "DeveloperToolsAvailability" -Value 2 -Type DWord

    # Pre-configure Managed Storage for the extension
    $managedPath = "$browserPath\3rdparty\extensions\$ChromeExtensionId\policy"
    New-Item -Path $managedPath -Force | Out-Null
    Set-ItemProperty -Path $managedPath -Name "server_url" -Value $ServerUrl -Type String
    if ($DeviceUid) { Set-ItemProperty -Path $managedPath -Name "device_uid" -Value $DeviceUid -Type String }
    if ($BrowserKey) { Set-ItemProperty -Path $managedPath -Name "browser_key" -Value $BrowserKey -Type String }
}

Write-Host "Tamper protection & enterprise policies applied successfully."
