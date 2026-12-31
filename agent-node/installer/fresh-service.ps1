param(
    [Parameter(Mandatory)]
    [ValidateSet('Check','Install','Remove','Watchdog')]
    [string]$Action,
    [string]$DiagnosticPath
)

$ErrorActionPreference = 'Stop'
$name = 'DeviceMonitoringAgent'
$watchdog = 'DeviceMonitoringAgentWatchdog'
$app = Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'DeviceAgent'
$data = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'DeviceAgent'
$exe = Join-Path $app 'DeviceAgentService.exe'
$key = "HKLM:\SYSTEM\CurrentControlSet\Services\$name"
$sc = Join-Path $env:SystemRoot 'System32\sc.exe'
$powershell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'

function Assert-CleanState {
    if (Test-Path -LiteralPath $key) {
        throw 'A DeviceAgent service already exists. Use the in-place upgrade package.'
    }
    if (Test-Path -LiteralPath $data) {
        throw 'An existing DeviceAgent state directory was found. Contact IT before installing.'
    }
    if (Get-ScheduledTask | Where-Object { $_.TaskName -in @($name, $watchdog) }) {
        throw 'An existing DeviceAgent scheduled task was found. Contact IT before installing.'
    }
}

function Assert-CleanDevice {
    Assert-CleanState
    if (Test-Path -LiteralPath $app) {
        throw 'The DeviceAgent installation directory already exists. Use the in-place upgrade package or contact IT.'
    }
    foreach ($profile in (Get-CimInstance Win32_UserProfile -Filter 'Special=False')) {
        if ($profile.LocalPath -and (Test-Path -LiteralPath (Join-Path $profile.LocalPath 'AppData\Local\DeviceAgent'))) {
            throw 'A per-user DeviceAgent installation was found. Contact IT before installing.'
        }
    }
    if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -eq 7878) {
        throw 'Local TCP port 7878 is in use. The employee enrollment page requires this port.'
    }
}

function New-ProtectedState {
    $admins = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
    $system = [Security.Principal.SecurityIdentifier]::new('S-1-5-18')
    $security = [Security.AccessControl.DirectorySecurity]::new()
    $security.SetOwner($admins)
    $security.SetAccessRuleProtection($true, $false)
    foreach ($identity in @($admins, $system)) {
        $rule = [Security.AccessControl.FileSystemAccessRule]::new(
            $identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
        )
        $security.AddAccessRule($rule)
    }

    $directory = [IO.Directory]::CreateDirectory($data, $security)
    $actual = $directory.GetAccessControl()
    $rules = @($actual.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]))
    if (($directory.Attributes -band [IO.FileAttributes]::ReparsePoint) -or !$actual.AreAccessRulesProtected -or
        $actual.GetOwner([Security.Principal.SecurityIdentifier]) -ne $admins -or $rules.Count -ne 2) {
        throw 'The DeviceAgent data directory failed its ACL verification.'
    }
    foreach ($identity in @($admins, $system)) {
        $matching = @($rules | Where-Object {
            $_.IdentityReference -eq $identity -and $_.AccessControlType -eq 'Allow' -and
            $_.FileSystemRights -eq 'FullControl' -and $_.InheritanceFlags -eq 'ContainerInherit,ObjectInherit' -and
            $_.PropagationFlags -eq 'None'
        })
        if ($matching.Count -ne 1) { throw 'An unexpected access rule was found on the DeviceAgent data directory.' }
    }
    $marker = [IO.File]::Open((Join-Path $data 'state-layout-v1'), [IO.FileMode]::CreateNew)
    $marker.Dispose()
}

function Invoke-ServiceCommand([string[]]$Arguments) {
    $message = & $sc @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "Windows Service configuration failed (sc.exe code $LASTEXITCODE): $message"
    }
}

function Assert-OwnService {
    $image = (Get-ItemProperty -LiteralPath $key -Name ImagePath).ImagePath
    if ($image.Trim().Trim('"') -ne $exe) { throw 'The DeviceAgent service points to a different executable. Contact IT.' }
}

function Remove-Registration {
    if (Test-Path -LiteralPath $key) { Assert-OwnService }
    $task = Get-ScheduledTask | Where-Object { $_.TaskName -eq $watchdog -and $_.TaskPath -eq '\' }
    if ($task) {
        $wasRunning = $task.State -eq 'Running'
        Disable-ScheduledTask -InputObject $task | Out-Null
        if ($wasRunning) { Stop-ScheduledTask -InputObject $task }
        Unregister-ScheduledTask -InputObject $task -Confirm:$false
    }
    if (Test-Path -LiteralPath $key) {
        $service = Get-Service -Name $name
        try {
            if ($service.Status -ne 'Stopped') {
                Stop-Service -InputObject $service
                $service.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(40))
            }
        } finally { $service.Dispose() }
        Invoke-ServiceCommand @('delete', $name)
    }
}

function Install-Registration {
    Assert-CleanState
    if ((Get-Item -LiteralPath $app).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw 'The installation directory must be a local Program Files directory.'
    }
    Get-Item -LiteralPath $exe | Out-Null
    New-ProtectedState

    $ownsService = $false
    try {
        New-Service -Name $name -DisplayName 'Company Device Monitoring Agent' -BinaryPathName ('"' + $exe + '"') -StartupType Automatic | Out-Null
        $ownsService = $true
        Invoke-ServiceCommand @('failure', $name, 'reset=', '86400', 'actions=', 'restart/5000/restart/10000/restart/30000')
        Invoke-ServiceCommand @('sdset', $name, 'D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLOCRRC;;;IU)(A;;CCLCSWLOCRRC;;;SU)(A;;CCLCSWLOCRRC;;;BU)')

        $script = Join-Path $app 'fresh-service.ps1'
        $arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $script + '" -Action Watchdog'
        $taskAction = New-ScheduledTaskAction -Execute $powershell -Argument $arguments -WorkingDirectory $app
        $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(5) -RepetitionInterval ([TimeSpan]::FromMinutes(5))
        $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
        $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::FromMinutes(2))
        Register-ScheduledTask -TaskName $watchdog -TaskPath '\' -Action $taskAction -Trigger $trigger -Principal $principal -Settings $settings | Out-Null

        Start-Service -Name $name
        (Get-Service -Name $name).WaitForStatus('Running', [TimeSpan]::FromSeconds(40))
        $lastReadinessError = ''
        $deadline = (Get-Date).AddSeconds(30)
        do {
            try {
                $listener = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 7878 -State Listen -ErrorAction SilentlyContinue
                if ($listener) {
                    $registeredService = Get-CimInstance Win32_Service -Filter "Name='$name'"
                    $node = Get-CimInstance Win32_Process -Filter "ProcessId=$($listener.OwningProcess)"
                    if ($node.ParentProcessId -ne $registeredService.ProcessId -or $node.ExecutablePath -ne (Join-Path $app 'node.exe')) {
                        throw 'The enrollment listener does not belong to the DeviceAgent service.'
                    }
                    $ready = Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:7878/setup' -MaximumRedirection 0 -TimeoutSec 2
                    if ($ready.StatusCode -eq 200 -and $ready.Content -match 'name="enrollment_token"') { return }
                }
            } catch {
                $lastReadinessError = $_.Exception.Message
            }
            Start-Sleep -Milliseconds 500
        } while ((Get-Date) -lt $deadline)
        throw "The LocalSystem Agent did not start its enrollment page on TCP port 7878. $lastReadinessError"
    } catch {
        if ($ownsService) {
            try { Remove-Registration }
            catch { Write-Warning 'Automatic rollback was incomplete. Contact IT before retrying.' }
        }
        throw
    }
}

try {
    switch ($Action) {
        'Check' { Assert-CleanDevice }
        'Install' { Install-Registration }
        'Remove' { Remove-Registration }
        'Watchdog' {
            if (Test-Path -LiteralPath $key) {
                Assert-OwnService
                if ((Get-Service -Name $name).Status -eq 'Stopped') { Start-Service -Name $name }
            }
        }
    }
} catch {
    if ($DiagnosticPath) { [IO.File]::WriteAllText($DiagnosticPath, $_.Exception.Message) }
    Write-Error $_.Exception.Message -ErrorAction Continue
    exit 1
}
