param(
    [string]$IsccPath = $env:ISCC_PATH,
    [string]$ServerUrl = ''
)

$ErrorActionPreference = 'Stop'

$installerDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$agentDir = Split-Path -Parent $installerDir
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

$installerDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$agentDir = Split-Path -Parent $installerDir
$repoRoot = Split-Path -Parent $agentDir
$distDir = Join-Path $repoRoot 'dist'
$stageDir = Join-Path $distDir 'stage'
$issFile = Join-Path $installerDir 'DeviceAgent.iss'
$vbsFile = Join-Path $installerDir 'run-agent.vbs'

if (-not (Test-Path -LiteralPath $distDir)) {
    New-Item -ItemType Directory -Path $distDir -Force | Out-Null
}

# Clean and recreate staging dir
if (Test-Path -LiteralPath $stageDir) {
    Remove-Item -LiteralPath $stageDir -Recurse -Force
}
New-Item -ItemType Directory -Path $stageDir -Force | Out-Null

# Locate host node.exe and npm.cmd
$nodeCmd = Get-Command 'node.exe' -ErrorAction SilentlyContinue
if (-not $nodeCmd) {
    throw 'node.exe was not found in PATH. Install Node.js 18+ LTS first.'
}
$nodeExeSource = $nodeCmd.Source

$npmCmd = Get-Command 'npm.cmd' -ErrorAction SilentlyContinue
if (-not $npmCmd) {
    throw 'npm.cmd was not found in PATH. Install Node.js 18+ LTS first.'
}

# Stage agent source/runtime files using same rules as make-package.ps1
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
$excludedDirs = @('node_modules', 'logs', 'installer', '.git')
$includedRuntimeExtensions = @('.js', '.ps1', '.bat')
$includedExactFiles = @('package.json', 'package-lock.json', 'README.md', 'INSTALL.txt', 'config.sample.json', 'MONITORING_POLICY.txt')

foreach ($entry in (Get-ChildItem -LiteralPath $agentDir -Force | Sort-Object Name)) {
    $name = $entry.Name

    if ($entry.PSIsContainer) {
        if ($excludedDirs -contains $name) {
            continue
        }
        $subFiles = Get-ChildItem -LiteralPath $entry.FullName -Recurse -File -Force
        foreach ($sf in $subFiles) {
            $relPath = $sf.FullName.Substring($agentDir.Length + 1)
            if ($relPath -match '(^|\\)(node_modules|logs|installer|\.git)(\\|$)' -or $sf.Name -like '*.log' -or $sf.Name -like 'test_*.js') {
                continue
            }
            $dest = Join-Path $stageDir $relPath
            $destParent = Split-Path -Parent $dest
            if (-not (Test-Path -LiteralPath $destParent)) {
                New-Item -ItemType Directory -Path $destParent -Force | Out-Null
            }
            Copy-Item -LiteralPath $sf.FullName -Destination $dest -Force
        }
        continue
    }

    if ($excludedExactFiles -contains $name -or $name -like '*.log' -or $name -like 'test_*.js') {
        continue
    }

    $ext = $entry.Extension.ToLowerInvariant()
    if (($includedRuntimeExtensions -contains $ext) -or ($includedExactFiles -contains $name)) {
        Copy-Item -LiteralPath $entry.FullName -Destination (Join-Path $stageDir $name) -Force
    }
}

# Bake build-time server URL into build_config.json and config.sample.json
$stagedBuildConfig = Join-Path $stageDir 'build_config.json'
$buildConfigContent = (@{ server_url = $ServerUrl } | ConvertTo-Json -Compress)
[System.IO.File]::WriteAllText($stagedBuildConfig, $buildConfigContent + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))

$stagedSampleConfig = Join-Path $stageDir 'config.sample.json'
if (-not (Test-Path -LiteralPath $stagedSampleConfig)) {
    $sampleContent = (@{ server_url = $ServerUrl } | ConvertTo-Json)
    [System.IO.File]::WriteAllText($stagedSampleConfig, $sampleContent + [Environment]::NewLine, (New-Object System.Text.UTF8Encoding($false)))
}

# Copy VBS launcher, migration helper, and portable node.exe into staging dir
Copy-Item -LiteralPath $vbsFile -Destination (Join-Path $stageDir 'run-agent.vbs') -Force
Copy-Item -LiteralPath (Join-Path $installerDir 'migrate-legacy-agent.ps1') -Destination (Join-Path $stageDir 'migrate-legacy-agent.ps1') -Force
Copy-Item -LiteralPath $nodeExeSource -Destination (Join-Path $stageDir 'node.exe') -Force

# Compile C# Windows Service wrapper (DeviceAgentService.exe) into staging dir
$serviceCs = Join-Path $agentDir 'service\DeviceAgentService.cs'
$serviceExe = Join-Path $stageDir 'DeviceAgentService.exe'
$cscExe = Get-ChildItem 'C:\Windows\Microsoft.NET\Framework64' -Recurse -Filter 'csc.exe' -ErrorAction SilentlyContinue |
    Sort-Object FullName -Descending |
    Select-Object -First 1 -ExpandProperty FullName
if (-not $cscExe) {
    throw '.NET Framework csc.exe was not found under C:\Windows\Microsoft.NET\Framework64'
}
& $cscExe /nologo /target:exe /optimize+ /r:System.ServiceProcess.dll "/out:$serviceExe" $serviceCs
if ($LASTEXITCODE -ne 0) {
    throw "Failed to compile DeviceAgentService.cs (exit $LASTEXITCODE)"
}

# Secret scan on staged application files (before npm ci)
$stagedFilesToScan = Get-ChildItem -LiteralPath $stageDir -Recurse -File -Force | Where-Object { $_.Extension.ToLowerInvariant() -ne '.exe' }
foreach ($file in $stagedFilesToScan) {
    $rel = $file.FullName.Substring($stageDir.Length + 1).Replace('\', '/')
    $lineNum = 0
    foreach ($line in [System.IO.File]::ReadLines($file.FullName)) {
        $lineNum++
        if ($line -match 'dvt_') {
            throw "SECRET SCAN ABORT: Found 'dvt_' in staged file '$rel' at line $lineNum."
        }
        if ($line -match 'ENROLL-') {
            $sanitized = $line -replace 'ENROLL-XXXX-XXXX-XXXX', '' -replace 'ENROLL-\[A-Z0-9\]\{4\}-\[A-Z0-9\]\{4\}-\[A-Z0-9\]\{4\}', ''
            if ($sanitized -match 'ENROLL-') {
                throw "SECRET SCAN ABORT: Found 'ENROLL-' in staged file '$rel' at line $lineNum."
            }
        }
    }
}

# Install production node_modules inside staging dir
Push-Location $stageDir
try {
    & $npmCmd.Source ci --omit=dev
    if ($LASTEXITCODE -ne 0) {
        throw "npm ci --omit=dev failed in staging directory with exit code $LASTEXITCODE"
    }
}
finally {
    Pop-Location
}

# Smoke test staged portable node.exe + native active-win import
$stagedNode = Join-Path $stageDir 'node.exe'
$stagedAgent = Join-Path $stageDir 'agent.js'
$verOutput = & $stagedNode $stagedAgent --version
if ($LASTEXITCODE -ne 0) {
    throw "Bundled node.exe smoke test failed (--version exited $LASTEXITCODE)."
}

# Read version from package.json
$pkg = Get-Content -LiteralPath (Join-Path $agentDir 'package.json') -Raw | ConvertFrom-Json
$appVersion = [string]$pkg.version
if ([string]::IsNullOrWhiteSpace($appVersion)) {
    throw 'Could not determine version from agent-node/package.json.'
}

$stagedFileCount = (Get-ChildItem -LiteralPath $stageDir -Recurse -File -Force).Count
Write-Output "Staged $($stagedFileCount) files in $stageDir (node.exe bundled, agent version $appVersion, server URL $ServerUrl)."

# Locate ISCC.exe in standard paths or PATH
$resolvedIscc = $null
if (-not [string]::IsNullOrWhiteSpace($IsccPath) -and (Test-Path -LiteralPath $IsccPath)) {
    $resolvedIscc = (Resolve-Path -LiteralPath $IsccPath).Path
}
if (-not $resolvedIscc) {
    $inPath = Get-Command 'ISCC.exe' -ErrorAction SilentlyContinue
    if ($inPath) {
        $resolvedIscc = $inPath.Source
    }
}
if (-not $resolvedIscc) {
    $standardPaths = @(
        'C:\Program Files (x86)\Inno Setup 6\ISCC.exe',
        'C:\Program Files\Inno Setup 6\ISCC.exe',
        (Join-Path $env:LOCALAPPDATA 'Programs\Inno Setup 6\ISCC.exe')
    )
    foreach ($candidate in $standardPaths) {
        if (Test-Path -LiteralPath $candidate) {
            $resolvedIscc = $candidate
            break
        }
    }
}

if (-not $resolvedIscc) {
    Write-Error (@"
[ERROR] Inno Setup 6 compiler (ISCC.exe) was not found in PATH or standard installation paths:
  - C:\Program Files (x86)\Inno Setup 6\ISCC.exe
  - C:\Program Files\Inno Setup 6\ISCC.exe
  - $env:LOCALAPPDATA\Programs\Inno Setup 6\ISCC.exe

Please install Inno Setup 6 (https://jrsoftware.org/isdl.php or: winget install JRSoftware.InnoSetup),
then re-run .\agent-node\installer\build-installer.ps1
"@)
    exit 1
}

$outBaseName = "DeviceAgent-Setup-$appVersion"
$outExePath = Join-Path $distDir "$outBaseName.exe"

& $resolvedIscc `
    "/DMyAppVersion=$appVersion" `
    "/DStageDir=$stageDir" `
    "/DOutputDir=$distDir" `
    "/DOutputBaseFilename=$outBaseName" `
    "/DDefaultServerUrl=$ServerUrl" `
    $issFile

if ($LASTEXITCODE -ne 0) {
    throw "ISCC.exe failed with exit code $LASTEXITCODE"
}

if (-not (Test-Path -LiteralPath $outExePath)) {
    throw "Expected installer output not found at $outExePath"
}

$exeInfo = Get-Item -LiteralPath $outExePath
$sha256 = (Get-FileHash -LiteralPath $outExePath -Algorithm SHA256).Hash
$sizeMb = [Math]::Round($exeInfo.Length / 1MB, 2)

Write-Output '========================================================'
Write-Output 'Windows Agent Installer Built Successfully'
Write-Output '========================================================'
Write-Output "Output Path  : $($exeInfo.FullName)"
Write-Output "Size         : $($exeInfo.Length) bytes ($sizeMb MB)"
Write-Output "SHA256       : $sha256"
Write-Output "Staged Files : $stagedFileCount"
Write-Output '========================================================'
