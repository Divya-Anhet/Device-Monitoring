param(
    [string]$AdminName = "Administrator",
    [int]$TimeoutSeconds = 120
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

if ($TimeoutSeconds -lt 5) { $TimeoutSeconds = 5 }
if ($TimeoutSeconds -gt 300) { $TimeoutSeconds = 300 }

$script:decision = "TIMEOUT"

$form = New-Object System.Windows.Forms.Form
$form.Text = "Remote Control Request"
$form.Width = 440
$form.Height = 200
$form.StartPosition = [System.Windows.Forms.FormStartPosition]::CenterScreen
$form.TopMost = $true
$form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::FixedDialog
$form.MaximizeBox = $false
$form.MinimizeBox = $false

$label = New-Object System.Windows.Forms.Label
$label.Text = "Admin $AdminName has requested remote control access to this device. Allow remote support via RustDesk?"
$label.Location = New-Object System.Drawing.Point(20, 20)
$label.Size = New-Object System.Drawing.Size(390, 56)
$label.Font = New-Object System.Drawing.Font("Segoe UI", 10)
$form.Controls.Add($label)

$subLabel = New-Object System.Windows.Forms.Label
$subLabel.Text = "You can end the session at any time. Request expires in $TimeoutSeconds seconds."
$subLabel.Location = New-Object System.Drawing.Point(20, 80)
$subLabel.Size = New-Object System.Drawing.Size(390, 24)
$subLabel.ForeColor = [System.Drawing.Color]::DimGray
$form.Controls.Add($subLabel)

$allowBtn = New-Object System.Windows.Forms.Button
$allowBtn.Text = "Allow"
$allowBtn.Location = New-Object System.Drawing.Point(220, 120)
$allowBtn.Size = New-Object System.Drawing.Size(90, 32)
$allowBtn.Add_Click({
    $script:decision = "ALLOW"
    $form.Close()
})
$form.Controls.Add($allowBtn)

$denyBtn = New-Object System.Windows.Forms.Button
$denyBtn.Text = "Deny"
$denyBtn.Location = New-Object System.Drawing.Point(320, 120)
$denyBtn.Size = New-Object System.Drawing.Size(90, 32)
$denyBtn.Add_Click({
    $script:decision = "DENY"
    $form.Close()
})
$form.Controls.Add($denyBtn)

$form.AcceptButton = $allowBtn
$form.CancelButton = $denyBtn

$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = $TimeoutSeconds * 1000
$timer.Add_Tick({
    $timer.Stop()
    $script:decision = "TIMEOUT"
    $form.Close()
})
$timer.Start()

[void]$form.ShowDialog()
$timer.Dispose()

Write-Output $script:decision
