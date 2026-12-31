param(
    [Parameter(Mandatory)][string]$IsccPath,
    [Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9][A-Za-z0-9-]{3,60}$')][string]$BuildId,
    [string]$ServerUrl = 'https://deicemonitoring.duckdns.org'
)

$ErrorActionPreference = 'Stop'
$agent = Split-Path -Parent $PSScriptRoot
$repo = Split-Path -Parent $agent
$dist = Join-Path $repo 'dist'
$baseline = Join-Path $dist 'device-agent-20261231-0917-svc4-g20-g21-windows-x64-upgrade.zip'
$previousHash = '7FB21CCC02603D1A9A5E9B19E343BE28AA045D7F42543F1FB7B49AB3FC499A97'
if ((Get-FileHash -LiteralPath $baseline).Hash -ne $previousHash) {
    throw 'Verified Windows baseline ZIP does not match the pinned SHA-256.'
}

$url = [Uri]$ServerUrl
if (!$url.IsAbsoluteUri -or ($url.Scheme -ne 'https' -and !($url.Scheme -eq 'http' -and $url.IsLoopback)) -or
    $url.UserInfo -or $url.Query -or $url.Fragment -or $url.AbsolutePath -ne '/') {
    throw 'Supply an HTTPS server origin, or an HTTP loopback origin for a QA build.'
}
$ServerUrl = $url.GetLeftPart([UriPartial]::Authority)

$setupId = "$BuildId-fresh"
$upgradeId = "$BuildId-upgrade"
$setupName = "DeviceAgent-Setup-$setupId-windows-x64.exe"
$upgradeName = "device-agent-$upgradeId-windows-x64.zip"
foreach ($file in @($setupName, $upgradeName)) {
    if (Test-Path -LiteralPath (Join-Path $dist $file)) { throw "Output already exists: $file" }
}

Add-Type -AssemblyName System.IO.Compression.FileSystem
$utf8 = [Text.UTF8Encoding]::new($false)
$work = Join-Path ([IO.Path]::GetTempPath()) ('deviceagent-release-' + [guid]::NewGuid().ToString('N'))
$upgrade = Join-Path $work 'upgrade'
$fresh = Join-Path $work 'fresh'
$output = Join-Path $work 'output'
New-Item -ItemType Directory -Path $work, $output | Out-Null

function Write-Manifest($Path, $Id, $SourceRecord) {
    $files = @(Get-ChildItem -LiteralPath $Path -File | Where-Object Name -ne 'node.exe' | Sort-Object Name | ForEach-Object {
        [ordered]@{ path = $_.Name; sha256 = (Get-FileHash -LiteralPath $_.FullName).Hash }
    })
    $manifest = [ordered]@{
        build_id = $Id
        package_version = '1.0.5'
        service_source_sha256 = $SourceRecord.service_source_sha256
        service_exe_sha256 = (Get-FileHash -LiteralPath (Join-Path $Path 'DeviceAgentService.exe')).Hash
        node_exe_sha256 = (Get-FileHash -LiteralPath (Join-Path $Path 'node.exe')).Hash
        node_version = $SourceRecord.node_version
        app_files = $files
    }
    [IO.File]::WriteAllText((Join-Path $Path 'upgrade-build.json'), ($manifest | ConvertTo-Json -Depth 6), $utf8)
}

try {
    [IO.Compression.ZipFile]::ExtractToDirectory($baseline, $upgrade)
    $oldManifest = Join-Path $upgrade 'upgrade-build.json'
    $sourceRecord = Get-Content -LiteralPath $oldManifest -Raw | ConvertFrom-Json
    if ((Get-FileHash -LiteralPath (Join-Path $agent 'service\DeviceAgentService.cs')).Hash -ne $sourceRecord.service_source_sha256) {
        throw 'The service source changed since the verified base release.'
    }
    [IO.File]::Delete($oldManifest)
    foreach ($file in @('agent.js','queue.js','setup_server.js','MONITORING_POLICY.txt')) {
        Copy-Item -LiteralPath (Join-Path $agent $file) -Destination (Join-Path $upgrade $file) -Force
    }
    foreach ($entry in $sourceRecord.app_files) {
        if ($entry.path -in @('DeviceAgentService.exe','build_config.json','config.sample.json','agent.js','queue.js','setup_server.js','MONITORING_POLICY.txt')) { continue }
        $source = Join-Path $agent $entry.path
        if ((Test-Path -LiteralPath $source -PathType Leaf) -and (Get-FileHash -LiteralPath $source).Hash -ne $entry.sha256) {
            throw "Unexpected runtime source change: $($entry.path). Review the verified payload list before building."
        }
    }

    $configPath = Join-Path $upgrade 'build_config.json'
    $config = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
    if ($config.server_url -ne $ServerUrl) {
        $json = @{ server_url = $ServerUrl } | ConvertTo-Json -Compress
        [IO.File]::WriteAllText($configPath, $json + [Environment]::NewLine, $utf8)
        [IO.File]::WriteAllText((Join-Path $upgrade 'config.sample.json'), $json + [Environment]::NewLine, $utf8)
    }

    Copy-Item -LiteralPath $upgrade -Destination $fresh -Recurse
    foreach ($file in @('INSTALL.txt','README.md','start-agent.bat','stop-agent.bat')) {
        [IO.File]::Delete((Join-Path $fresh $file))
    }
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'fresh-service.ps1') -Destination $fresh
    $instructions = @"
DeviceAgent Fresh Setup $setupId
Management server: $ServerUrl

Open DeviceAgent Enrollment from the Start menu and enter the one-time token provided by IT.
If the browser does not open, visit http://127.0.0.1:7878/setup on this laptop.
Keep your token in the enrollment page; do not put it in a shell command or send it to others.
The Employee Monitoring Policy is available in MONITORING_POLICY.txt.
If the page has closed after successful enrollment, refer to your IT-issued test instructions.
"@
    [IO.File]::WriteAllText((Join-Path $fresh 'INSTALL.txt'), $instructions, $utf8)
    Write-Manifest $upgrade $upgradeId $sourceRecord
    Write-Manifest $fresh $setupId $sourceRecord

    $compiler = (Resolve-Path -LiteralPath $IsccPath).Path
    & $compiler "/DStageDir=$fresh" "/DOutputDir=$output" "/DBuildId=$setupId" (Join-Path $PSScriptRoot 'DeviceAgentFresh.iss')
    if ($LASTEXITCODE -ne 0 -or !(Test-Path -LiteralPath (Join-Path $output $setupName))) { throw 'Inno Setup compilation failed.' }
    $targetZip = Join-Path $output $upgradeName
    [IO.Compression.ZipFile]::CreateFromDirectory($upgrade, $targetZip, [IO.Compression.CompressionLevel]::Optimal, $false)
    $zip = [IO.Compression.ZipFile]::OpenRead($targetZip)
    try {
        $hash = [Security.Cryptography.SHA256]::Create()
        foreach ($file in Get-ChildItem -LiteralPath $upgrade -Recurse -File -Force) {
            $relative = $file.FullName.Substring($upgrade.Length + 1)
            $entry = $zip.GetEntry($relative)
            if (!$entry) { $entry = $zip.GetEntry($relative.Replace('\','/')) }
            if (!$entry) { throw "Missing ZIP entry: $relative" }
            $stream = $entry.Open()
            try { $packedHash = [BitConverter]::ToString($hash.ComputeHash($stream)).Replace('-','') }
            finally { $stream.Dispose() }
            if ($packedHash -ne (Get-FileHash -LiteralPath $file.FullName).Hash) { throw "ZIP payload differs: $relative" }
        }
    } finally {
        $zip.Dispose()
        $hash.Dispose()
    }

    foreach ($file in @($setupName, $upgradeName)) {
        $final = Join-Path $dist $file
        Copy-Item -LiteralPath (Join-Path $output $file) -Destination $final
        $checksum = (Get-FileHash -LiteralPath $final).Hash
        [IO.File]::WriteAllText("$final.sha256", "$($checksum.ToLowerInvariant()) *$file" + [Environment]::NewLine, [Text.Encoding]::ASCII)
        Write-Output "$checksum $final"
    }
    foreach ($build in @(@($fresh,$setupId), @($upgrade,$upgradeId))) {
        Copy-Item -LiteralPath (Join-Path $build[0] 'upgrade-build.json') -Destination (Join-Path $dist "$($build[1])-manifest.json")
    }
    Get-AuthenticodeSignature -LiteralPath (Join-Path $dist $setupName) | Select-Object Status, StatusMessage
} finally {
    if ($work -match '[\\/]deviceagent-release-[0-9a-f]{32}$' -and [IO.Path]::GetFullPath($work) -eq $work) {
        Remove-Item -LiteralPath $work -Recurse -Force
    }
}
