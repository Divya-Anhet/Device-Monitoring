param(
    [string]$CompanyName = "Company IT",
    [string]$PolicyPath = (Join-Path $PSScriptRoot "MONITORING_POLICY.txt"),
    [switch]$ShowFirstRunNotice
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

$menu = New-Object System.Windows.Forms.ContextMenuStrip

$titleItem = New-Object System.Windows.Forms.ToolStripMenuItem
$titleItem.Text = "Monitored by $CompanyName"
$titleItem.Enabled = $false
$menu.Items.Add($titleItem) | Out-Null

$policyItem = New-Object System.Windows.Forms.ToolStripMenuItem
$policyItem.Text = "View Monitoring Policy"
$policyItem.Add_Click({
    if (Test-Path -LiteralPath $PolicyPath) {
        Start-Process -FilePath "notepad.exe" -ArgumentList "`"$PolicyPath`""
    }
})
$menu.Items.Add($policyItem) | Out-Null

$notify = New-Object System.Windows.Forms.NotifyIcon
$notify.Icon = [System.Drawing.SystemIcons]::Shield
$notify.Text = "Monitored by $CompanyName"
$notify.ContextMenuStrip = $menu
$notify.Visible = $true

if ($ShowFirstRunNotice) {
    $notify.ShowBalloonTip(
        6000,
        "Monitored by $CompanyName",
        "Collects device status, app usage, idle & session events. Never collects keystrokes, passwords, webcam, or microphone.",
        [System.Windows.Forms.ToolTipIcon]::Info
    )
}

[System.Windows.Forms.Application]::Run()
