<#
.SYNOPSIS
    Migrates legacy per-user DeviceAgent installs (%LocalAppData%\DeviceAgent) across all user profiles
    to the machine-wide Program Files / ProgramData service layout.
    - Never reuses old api_token or user-scoped device_secret.dpapi/secrets.dpapi (fresh admin enrollment required).
    - Never treats legacy lock_state.json as authoritative (server lock state is authoritative).
#>
param(
    [string]$DataDir = (Join-Path $env:ProgramData 'DeviceAgent'),
    [string]$DefaultServerUrl = 'https://monitor.araza.co.in',
    [string[]]$ProfilePathsOverride = @(),
    [switch]$SkipSystemSideEffects
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path -LiteralPath $DataDir)) {
    New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
}

$profilePaths = @()
if ($ProfilePathsOverride.Count -gt 0) {
    $profilePaths = @($ProfilePathsOverride | ForEach-Object { $_ -split ',' } | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
} else {
    $profileListKey = 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList'
    if (Test-Path $profileListKey) {
        Get-ChildItem $profileListKey | ForEach-Object {
            $sid = $_.PSChildName
            if ($sid -notin @('S-1-5-18', 'S-1-5-19', 'S-1-5-20')) {
                $p = (Get-ItemProperty -LiteralPath $_.PSPath -ErrorAction SilentlyContinue).ProfileImagePath
                if ($p -and (Test-Path -LiteralPath $p)) {
                    $profilePaths += $p
                }
            }
        }
    }
}

if (-not $SkipSystemSideEffects) {
    # Stop any running legacy user-profile agent processes
    Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object {
        ($_.CommandLine -like '*AppData\Local\DeviceAgent*') -or
        ($_.ExecutablePath -like '*AppData\Local\DeviceAgent*')
    } | ForEach-Object {
        Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
    }

    # Remove legacy HKU Run entries across mounted user hives
    Get-ChildItem 'Registry::HKEY_USERS' -ErrorAction SilentlyContinue | ForEach-Object {
        $runKey = Join-Path $_.PSPath 'Software\Microsoft\Windows\CurrentVersion\Run'
        if (Test-Path $runKey) {
            Remove-ItemProperty -LiteralPath $runKey -Name 'DeviceMonitoringAgent' -ErrorAction SilentlyContinue
        }
    }

    # Also clean Run keys from unloaded user NTUSER.DAT hives
    foreach ($profilePath in $profilePaths) {
        $ntuser = Join-Path $profilePath 'NTUSER.DAT'
        if (Test-Path -LiteralPath $ntuser) {
            $tempHive = 'HKU\DeviceAgentMig_' + ([guid]::NewGuid().ToString('N').Substring(0, 8))
            $loaded = $false
            try {
                & reg.exe load $tempHive $ntuser 2>$null | Out-Null
                if ($LASTEXITCODE -eq 0) {
                    $loaded = $true
                    & reg.exe delete "$tempHive\Software\Microsoft\Windows\CurrentVersion\Run" /v "DeviceMonitoringAgent" /f 2>$null | Out-Null
                }
            } finally {
                if ($loaded) {
                    [gc]::Collect()
                    & reg.exe unload $tempHive 2>$null | Out-Null
                }
            }
        }
    }

    # Remove legacy per-user Scheduled Task if present
    schtasks.exe /Delete /F /TN 'DeviceMonitoringAgent' 2>$null | Out-Null
}

$migratedCount = 0
$discoveredServerUrl = ''

foreach ($profilePath in $profilePaths) {
    $legacyDir = Join-Path $profilePath 'AppData\Local\DeviceAgent'
    if (-not (Test-Path -LiteralPath $legacyDir)) {
        continue
    }

    $legacyCfgPath = Join-Path $legacyDir 'config.json'
    if (Test-Path -LiteralPath $legacyCfgPath) {
        try {
            $legacyCfg = Get-Content -LiteralPath $legacyCfgPath -Raw | ConvertFrom-Json
            if (-not $discoveredServerUrl -and $legacyCfg.server_url -and ($legacyCfg.server_url -match '^https://')) {
                $discoveredServerUrl = $legacyCfg.server_url.Trim().TrimEnd('/')
            }
        } catch {}
    }

    # Remove legacy secrets, tokens, lock_state.json, and directory
    Remove-Item -LiteralPath $legacyDir -Recurse -Force -ErrorAction SilentlyContinue
    $migratedCount++
}

$targetCfgPath = Join-Path $DataDir 'config.json'
if (-not (Test-Path -LiteralPath $targetCfgPath)) {
    $serverUrl = if ($DefaultServerUrl) { $DefaultServerUrl.Trim().TrimEnd('/') } elseif ($discoveredServerUrl) { $discoveredServerUrl } else { 'https://monitor.araza.co.in' }
    $newCfg = @{ server_url = $serverUrl } | ConvertTo-Json
    [System.IO.File]::WriteAllText($targetCfgPath, $newCfg + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))
}

Write-Output "Migrated $migratedCount legacy per-user profile(s); fresh enrollment required for credential rotation."
