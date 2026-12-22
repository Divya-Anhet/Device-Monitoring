<#
.SYNOPSIS
    Standalone recovery script for Windows endpoints.
    Removes DeviceMonitoringAgent service, DeviceMonitoringAgentWatchdog scheduled task,
    running lock overlays / helpers, and Chrome/Edge enterprise URLBlocklist & Incognito policies.
    Can be run from an Administrator account or Windows Safe Mode (with Command Prompt / PowerShell).
#>
param(
    [string]$InstallDir = "C:\Program Files\DeviceAgent",
    [string]$DataDir = "C:\ProgramData\DeviceAgent",
    [switch]$KeepData
)

$ErrorActionPreference = "Continue"

Write-Host "1. Removing DeviceMonitoringAgentWatchdog scheduled task..."
schtasks.exe /Change /TN "DeviceMonitoringAgentWatchdog" /Disable 2>$null | Out-Null
schtasks.exe /End /TN "DeviceMonitoringAgentWatchdog" 2>$null | Out-Null
schtasks.exe /Delete /F /TN "DeviceMonitoringAgentWatchdog" 2>$null | Out-Null
schtasks.exe /Delete /F /TN "DeviceMonitoringAgent" 2>$null | Out-Null

Write-Host "2. Stopping and deleting DeviceMonitoringAgent service..."
sc.exe stop DeviceMonitoringAgent 2>$null | Out-Null
Start-Sleep -Seconds 2
sc.exe delete DeviceMonitoringAgent 2>$null | Out-Null

Write-Host "3. Terminating running agent, helper, and lock overlay processes..."
Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object {
    ($_.CommandLine -like "*DeviceAgent*") -or
    ($_.CommandLine -like "*lock_overlay.ps1*") -or
    ($_.CommandLine -like "*session_helper_agent.js*") -or
    ($_.CommandLine -like "*screen_indicator.ps1*") -or
    ($_.CommandLine -like "*tray_icon.ps1*")
} | ForEach-Object {
    Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
}

Write-Host "4. Removing Chrome and Edge enterprise policies..."
foreach ($base in @(
    "HKLM:\SOFTWARE\Policies\Google\Chrome",
    "HKLM:\SOFTWARE\Policies\Microsoft\Edge"
)) {
    Remove-Item -Path "$base\URLBlocklist" -Recurse -Force -ErrorAction SilentlyContinue
    Remove-ItemProperty -Path $base -Name "IncognitoModeAvailability" -ErrorAction SilentlyContinue
    Remove-ItemProperty -Path $base -Name "InPrivateModeAvailability" -ErrorAction SilentlyContinue
    Remove-ItemProperty -Path $base -Name "DeveloperToolsAvailability" -ErrorAction SilentlyContinue
    Remove-Item -Path "$base\ExtensionInstallForcelist" -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Host "5. Cleaning up files..."
if (Test-Path -LiteralPath $InstallDir) {
    Remove-Item -LiteralPath $InstallDir -Recurse -Force -ErrorAction SilentlyContinue
}
if (-not $KeepData -and (Test-Path -LiteralPath $DataDir)) {
    Remove-Item -LiteralPath $DataDir -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Host "Windows DeviceMonitoringAgent recovery completed."
