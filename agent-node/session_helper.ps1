# session_helper.ps1 - Monitors Windows Session Switch & User Idle Time
# Outputs newline-delimited JSON objects to standard output:
# {"event": "session", "type": "logon"|"logoff"|"lock"|"unlock", "user": "..."}
# {"event": "idle", "idle_seconds": 12}

[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

# C# Win32 API interop for GetLastInputInfo
$code = @"
using System;
using System.Runtime.InteropServices;

public class Win32Idle {
    [StructLayout(LayoutKind.Sequential)]
    public struct LASTINPUTINFO {
        public uint cbSize;
        public uint dwTime;
    }

    [DllImport("user32.dll")]
    public static extern bool GetLastInputInfo(ref LASTINPUTINFO plii);

    public static uint GetIdleMilliseconds() {
        LASTINPUTINFO info = new LASTINPUTINFO();
        info.cbSize = (uint)Marshal.SizeOf(info);
        if (GetLastInputInfo(ref info)) {
            uint tickCount = (uint)Environment.TickCount;
            return tickCount - info.dwTime;
        }
        return 0;
    }
}
"@

try {
    Add-Type -TypeDefinition $code -Language CSharp
} catch {
    # Type might already be loaded
}

# Register SessionSwitch EventHandler
try {
    Register-ObjectEvent -InputObject ([Microsoft.Win32.SystemEvents]) -EventName 'SessionSwitch' -SourceIdentifier 'SessionSwitchEvent' -Action {
        $reason = $event.SourceEventArgs.Reason.ToString()
        $type = ""
        switch ($reason) {
            "SessionLock"    { $type = "lock" }
            "SessionUnlock"  { $type = "unlock" }
            "SessionLogon"   { $type = "logon" }
            "SessionLogoff"  { $type = "logoff" }
        }
        if ($type -ne "") {
            $user = [System.Environment]::UserName
            $obj = @{
                event = "session"
                type = $type
                user = $user
            }
            Write-Output ($obj | ConvertTo-Json -Compress)
        }
    } | Out-Null
} catch {
    # If registration fails, fallback loop will detect LogonUI
}

# Polling Loop for Idle Seconds and LogonUI fallback
$prevLogonUi = $false

while ($true) {
    Start-Sleep -Seconds 3

    # Check Idle time
    try {
        $idleMs = [Win32Idle]::GetIdleMilliseconds()
        $idleSec = [Math]::Floor($idleMs / 1000)
        $idleObj = @{
            event = "idle"
            idle_seconds = $idleSec
        }
        Write-Output ($idleObj | ConvertTo-Json -Compress)
    } catch {}

    # Fallback lock/unlock detection via LogonUI process
    try {
        $logonUi = Get-Process -Name "LogonUI" -ErrorAction SilentlyContinue
        $isLocked = ($logonUi -ne $null)
        if ($isLocked -ne $prevLogonUi) {
            $prevLogonUi = $isLocked
            $type = if ($isLocked) { "lock" } else { "unlock" }
            $obj = @{
                event = "session"
                type = $type
                user = [System.Environment]::UserName
            }
            Write-Output ($obj | ConvertTo-Json -Compress)
        }
    } catch {}
}
