param(
    [string]$AdminName = "Administrator",
    [int]$TimeoutSeconds = 30,
    [switch]$CanRemember,
    [switch]$RemoteSupport
)

if ($RemoteSupport) {
    $CanRemember = $false
    $AdminName = $env:DEVICE_AGENT_SUPPORT_REQUESTER
    if ([string]::IsNullOrWhiteSpace($AdminName)) { $AdminName = "Administrator" }
}

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
[System.Windows.Forms.Application]::EnableVisualStyles()

$foregroundCode = @"
using System;
using System.Runtime.InteropServices;

public static class ConsentWindowHelper {
    [DllImport("user32.dll")]
    public static extern IntPtr GetForegroundWindow();

    [DllImport("user32.dll")]
    public static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint lpdwProcessId);

    [DllImport("kernel32.dll")]
    public static extern uint GetCurrentThreadId();

    [DllImport("user32.dll")]
    public static extern bool AttachThreadInput(uint idAttach, uint idAttachTo, bool fAttach);

    [DllImport("user32.dll")]
    public static extern bool SetForegroundWindow(IntPtr hWnd);

    [DllImport("user32.dll")]
    public static extern bool BringWindowToTop(IntPtr hWnd);

    [DllImport("user32.dll")]
    public static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);

    public static void ForceForeground(IntPtr hWnd) {
        if (hWnd == IntPtr.Zero) return;
        IntPtr fgWnd = GetForegroundWindow();
        uint currentThread = GetCurrentThreadId();
        uint unusedPid;
        uint fgThread = fgWnd != IntPtr.Zero ? GetWindowThreadProcessId(fgWnd, out unusedPid) : 0;

        ShowWindow(hWnd, 9);
        if (fgThread != 0 && fgThread != currentThread) {
            AttachThreadInput(fgThread, currentThread, true);
            try {
                BringWindowToTop(hWnd);
                SetForegroundWindow(hWnd);
            } finally {
                AttachThreadInput(fgThread, currentThread, false);
            }
        } else {
            BringWindowToTop(hWnd);
            SetForegroundWindow(hWnd);
        }
    }
}
"@

try {
    Add-Type -TypeDefinition $foregroundCode -Language CSharp
} catch {}

$script:decision = "DENY"
$script:decided = $false
$script:remaining = [Math]::Max(1, $TimeoutSeconds)

$form = New-Object System.Windows.Forms.Form
$form.Text = if ($RemoteSupport) { "Device Monitoring Remote Support" } else { "DeviceMonitoringScreenConsent" }
$form.ClientSize = New-Object System.Drawing.Size(440, 215)
$form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::FixedDialog
$form.StartPosition = [System.Windows.Forms.FormStartPosition]::CenterScreen
$form.MaximizeBox = $false
$form.MinimizeBox = $false
$form.TopMost = $true
$form.ShowInTaskbar = $true
$form.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
$form.ForeColor = [System.Drawing.Color]::White

$msgLabel = New-Object System.Windows.Forms.Label
$msgLabel.Text = if ($RemoteSupport) {
    "$AdminName is requesting remote control through RustDesk. Approve?"
} else { "$AdminName is requesting to view your screen. Allow?" }
$msgLabel.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Bold)
$msgLabel.Location = New-Object System.Drawing.Point(22, 20)
$msgLabel.Size = New-Object System.Drawing.Size(390, 48)
$msgLabel.ForeColor = [System.Drawing.Color]::FromArgb(248, 250, 252)

$subLabel = New-Object System.Windows.Forms.Label
$subLabel.Text = if ($RemoteSupport) {
    "Confirm the incoming connection in RustDesk as well. You can disconnect in RustDesk."
} else { "View-only screen session. No remote control, audio, or clipboard access." }
$subLabel.Font = New-Object System.Drawing.Font("Segoe UI", 8.5)
$subLabel.Location = New-Object System.Drawing.Point(22, 72)
$subLabel.Size = New-Object System.Drawing.Size(390, 24)
$subLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)

$countdownLabel = New-Object System.Windows.Forms.Label
$countdownLabel.Text = "Auto-denying in $($script:remaining)s"
$countdownLabel.Font = New-Object System.Drawing.Font("Segoe UI", 9, [System.Drawing.FontStyle]::Regular)
$countdownLabel.Location = New-Object System.Drawing.Point(22, 102)
$countdownLabel.Size = New-Object System.Drawing.Size(220, 22)
$countdownLabel.ForeColor = [System.Drawing.Color]::FromArgb(251, 191, 36)

$rememberBox = New-Object System.Windows.Forms.CheckBox
$rememberBox.Text = "Allow this admin's future requests without prompting. Stop on the sharing bar resets this choice."
$rememberBox.Location = New-Object System.Drawing.Point(22, 127)
$rememberBox.Size = New-Object System.Drawing.Size(392, 36)
$rememberBox.ForeColor = [System.Drawing.Color]::White
$rememberBox.Visible = $CanRemember.IsPresent

$allowBtn = New-Object System.Windows.Forms.Button
$allowBtn.Text = "Allow"
$allowBtn.Size = New-Object System.Drawing.Size(95, 34)
$allowBtn.Location = New-Object System.Drawing.Point(210, 171)
$allowBtn.BackColor = [System.Drawing.Color]::FromArgb(16, 185, 129)
$allowBtn.ForeColor = [System.Drawing.Color]::White
$allowBtn.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$allowBtn.FlatAppearance.BorderSize = 0
$allowBtn.Add_Click({
    $script:decision = if ($CanRemember -and $rememberBox.Checked) { "ALLOW_FUTURE" } else { "ALLOW" }
    $script:decided = $true
    $form.Close()
})

$denyBtn = New-Object System.Windows.Forms.Button
$denyBtn.Text = "Deny"
$denyBtn.Size = New-Object System.Drawing.Size(95, 34)
$denyBtn.Location = New-Object System.Drawing.Point(317, 171)
$denyBtn.BackColor = [System.Drawing.Color]::FromArgb(225, 29, 72)
$denyBtn.ForeColor = [System.Drawing.Color]::White
$denyBtn.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$denyBtn.FlatAppearance.BorderSize = 0
$denyBtn.Add_Click({
    $script:decision = "DENY"
    $script:decided = $true
    $form.Close()
})

$form.AcceptButton = $null
$form.CancelButton = $denyBtn
$form.Controls.AddRange(@($msgLabel, $subLabel, $countdownLabel, $rememberBox, $allowBtn, $denyBtn))

$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = 1000
$timer.Add_Tick({
    $form.TopMost = $true
    $script:remaining--
    if ($script:remaining -le 0) {
        $timer.Stop()
        $script:decision = if ($RemoteSupport) { "TIMEOUT" } else { "DENY" }
        $script:decided = $true
        $form.Close()
        return
    }
    $countdownLabel.Text = "Auto-denying in $($script:remaining)s"
})
$timer.Start()

$form.Add_Shown({
    try { [System.Media.SystemSounds]::Exclamation.Play() } catch {}
    $form.TopMost = $false
    $form.TopMost = $true
    $form.BringToFront()
    $form.Activate()
    try { [ConsentWindowHelper]::ForceForeground($form.Handle) } catch {}
})

$form.Add_FormClosing({
    $timer.Stop()
    if (-not $script:decided) {
        $script:decision = "DENY"
    }
})

[void][System.Windows.Forms.Application]::Run($form)
[Console]::WriteLine($script:decision)
[Console]::Out.Flush()
