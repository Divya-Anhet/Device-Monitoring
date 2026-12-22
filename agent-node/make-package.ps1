param(
    [string]$ServerUrl = ''
)

$ErrorActionPreference = 'Stop'

$agentDir = Split-Path -Parent $MyInvocation.MyCommand.Path
if ([string]::IsNullOrWhiteSpace($ServerUrl)) {
    if (-not [string]::IsNullOrWhiteSpace($env:DEVICE_MONITORING_SERVER_URL)) {
        $ServerUrl = $env:DEVICE_MONITORING_SERVER_URL
    } elseif (-not [string]::IsNullOrWhiteSpace($env:SERVER_URL)) {
        $ServerUrl = $env:SERVER_URL
    } else {
        $ServerUrl = (node -e "console.log(require(process.argv[1]).FALLBACK_SERVER_URL)" (Join-Path $agentDir 'server_config.js')).Trim()
    }
}
$ServerUrl = $ServerUrl.Trim().TrimEnd('/')
if ($ServerUrl -notmatch '^https?://.+') {
    throw "Invalid ServerUrl '$ServerUrl'. Must start with http:// or https://"
}

$agentDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$repoRoot = Split-Path -Parent $agentDir
$distDir = Join-Path $repoRoot 'dist'

if (-not (Test-Path -LiteralPath $distDir)) {
    New-Item -ItemType Directory -Path $distDir -Force | Out-Null
}

$timestamp = Get-Date -Format 'yyyyMMdd-HHmm'
$zipName = "device-agent-$timestamp.zip"
$zipPath = Join-Path $distDir $zipName

$excludedExactFiles = @(
    'config.json',
    'build_config.json',
    'secrets.dpapi',
    'device_secret.dpapi',
    'offline_queue.json',
    'offline_unlock_queue.json',
    'rejected_activities.json',
    'lock_state.json',
    'executed_commands.json',
    'emergency_unlock.txt',
    'unlock.signal',
    'agent.lock',
    'make-package.ps1',
    '.gitignore'
)

$excludedDirs = @(
    'node_modules',
    'logs',
    'installer',
    '.git'
)

$includedRuntimeExtensions = @('.js', '.ps1', '.bat')
$includedExactFiles = @('package.json', 'package-lock.json', 'README.md', 'INSTALL.txt', 'config.sample.json')

$stageDir = Join-Path ([System.IO.Path]::GetTempPath()) ("device-agent-stage-" + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $stageDir -Force | Out-Null

$includedFiles = New-Object System.Collections.Generic.List[string]
$excludedFound = New-Object System.Collections.Generic.List[string]

try {
    $entries = Get-ChildItem -LiteralPath $agentDir -Force | Sort-Object Name

    foreach ($entry in $entries) {
        $name = $entry.Name

        if ($entry.PSIsContainer) {
            if ($excludedDirs -contains $name) {
                $excludedFound.Add("$name/")
                continue
            }

            # Check subdirectories for excluded folders like .git or logs, or log files
            $subFiles = Get-ChildItem -LiteralPath $entry.FullName -Recurse -File -Force
            foreach ($sf in $subFiles) {
                $relPath = $sf.FullName.Substring($agentDir.Length + 1)
                if ($relPath -match '(^|\\)(node_modules|logs|\.git)(\\|$)' -or $sf.Name -like '*.log' -or $sf.Name -like 'test_*.js') {
                    $excludedFound.Add($relPath.Replace('\', '/'))
                    continue
                }
                $dest = Join-Path $stageDir $relPath
                $destParent = Split-Path -Parent $dest
                if (-not (Test-Path -LiteralPath $destParent)) {
                    New-Item -ItemType Directory -Path $destParent -Force | Out-Null
                }
                Copy-Item -LiteralPath $sf.FullName -Destination $dest -Force
                $includedFiles.Add($relPath.Replace('\', '/'))
            }
            continue
        }

        if ($excludedExactFiles -contains $name) {
            $excludedFound.Add($name)
            continue
        }

        if ($name -like '*.log') {
            $excludedFound.Add($name)
            continue
        }

        if ($name -like 'test_*.js') {
            $excludedFound.Add($name)
            continue
        }

        $ext = $entry.Extension.ToLowerInvariant()
        if (($includedRuntimeExtensions -contains $ext) -or ($includedExactFiles -contains $name)) {
            Copy-Item -LiteralPath $entry.FullName -Destination (Join-Path $stageDir $name) -Force
            $includedFiles.Add($name)
        } else {
            $excludedFound.Add($name)
        }
    }

    # Write build-time server URL config (fixed default for /setup and console enrollment)
    $stagedBuildConfig = Join-Path $stageDir 'build_config.json'
    $buildConfigContent = (@{ server_url = $ServerUrl } | ConvertTo-Json -Compress)
    [System.IO.File]::WriteAllText($stagedBuildConfig, $buildConfigContent + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))
    $includedFiles.Add('build_config.json')

    # Include clean config.sample.json if not already present
    $stagedSampleConfig = Join-Path $stageDir 'config.sample.json'
    if (-not (Test-Path -LiteralPath $stagedSampleConfig)) {
        $sampleContent = (@{ server_url = $ServerUrl } | ConvertTo-Json)
        [System.IO.File]::WriteAllText($stagedSampleConfig, $sampleContent + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))
        $includedFiles.Add('config.sample.json')
    }

    # Pre-zip secret scan: abort immediately on any real dvt_ token or ENROLL- token
    $stagedFiles = Get-ChildItem -LiteralPath $stageDir -Recurse -File -Force
    foreach ($file in $stagedFiles) {
        $rel = $file.FullName.Substring($stageDir.Length + 1).Replace('\', '/')
        $lineNum = 0
        foreach ($line in [System.IO.File]::ReadLines($file.FullName)) {
            $lineNum++
            if ($line -match 'dvt_') {
                throw "SECRET SCAN ABORT: Found 'dvt_' in staged file '$rel' at line $lineNum."
            }
            if ($line -match 'ENROLL-') {
                # Allow documented format placeholder and validation regex only; abort on any real token or unexpected literal
                $sanitized = $line -replace 'ENROLL-XXXX-XXXX-XXXX', '' -replace 'ENROLL-\[A-Z0-9\]\{4\}-\[A-Z0-9\]\{4\}-\[A-Z0-9\]\{4\}', ''
                if ($sanitized -match 'ENROLL-') {
                    throw "SECRET SCAN ABORT: Found 'ENROLL-' in staged file '$rel' at line $lineNum."
                }
            }
        }
    }

    if (Test-Path -LiteralPath $zipPath) {
        Remove-Item -LiteralPath $zipPath -Force
    }

    Compress-Archive -Path (Join-Path $stageDir '*') -DestinationPath $zipPath -CompressionLevel Optimal

    $zipInfo = Get-Item -LiteralPath $zipPath
    $sizeKb = [Math]::Round($zipInfo.Length / 1KB, 2)

    Write-Output "========================================================"
    Write-Output "Windows Agent Package Built Successfully"
    Write-Output "========================================================"
    Write-Output "ZIP Path   : $($zipInfo.FullName)"
    Write-Output "Server URL : $ServerUrl"
    Write-Output "File Count : $($includedFiles.Count)"
    Write-Output "ZIP Size   : $($zipInfo.Length) bytes ($sizeKb KB)"
    Write-Output ""
    Write-Output "Included Files ($($includedFiles.Count)):"
    foreach ($f in ($includedFiles | Sort-Object)) {
        Write-Output "  + $f"
    }
    Write-Output ""
    Write-Output "Excluded Items Found & Skipped ($($excludedFound.Count)):"
    foreach ($e in ($excludedFound | Sort-Object)) {
        Write-Output "  - $e"
    }
    Write-Output "========================================================"
}
finally {
    if (Test-Path -LiteralPath $stageDir) {
        Remove-Item -LiteralPath $stageDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
