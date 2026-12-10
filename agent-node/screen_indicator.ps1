param(
    [string]$AdminName = "Administrator"
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
[System.Windows.Forms.Application]::EnableVisualStyles()

$workArea = [System.Windows.Forms.Screen]::PrimaryScreen.WorkingArea
$barWidth = 430
$barHeight = 38
$posX = [int]($workArea.X + (($workArea.Width - $barWidth) / 2))
$posY = [int]($workArea.Y + 6)

$form = New-Object System.Windows.Forms.Form
$form.Text = "DeviceMonitoringScreenIndicator"
$form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::None
$form.StartPosition = [System.Windows.Forms.FormStartPosition]::Manual
$form.Size = New-Object System.Drawing.Size($barWidth, $barHeight)
$form.Location = New-Object System.Drawing.Point($posX, $posY)
$form.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
$form.ForeColor = [System.Drawing.Color]::White
$form.TopMost = $true
$form.ShowInTaskbar = $false

$dot = New-Object System.Windows.Forms.Panel
$dot.Size = New-Object System.Drawing.Size(10, 10)
$dot.Location = New-Object System.Drawing.Point(14, 14)
$dot.BackColor = [System.Drawing.Color]::FromArgb(239, 68, 68)

$label = New-Object System.Windows.Forms.Label
$label.Text = "Your screen is being viewed by $AdminName"
$label.Font = New-Object System.Drawing.Font("Segoe UI", 9, [System.Drawing.FontStyle]::Bold)
$label.ForeColor = [System.Drawing.Color]::FromArgb(248, 250, 252)
$label.Location = New-Object System.Drawing.Point(32, 9)
$label.Size = New-Object System.Drawing.Size(310, 20)

$stopBtn = New-Object System.Windows.Forms.Button
$stopBtn.Text = "Stop"
$stopBtn.Size = New-Object System.Drawing.Size(70, 26)
$stopBtn.Location = New-Object System.Drawing.Point(348, 6)
$stopBtn.BackColor = [System.Drawing.Color]::FromArgb(225, 29, 72)
$stopBtn.ForeColor = [System.Drawing.Color]::White
$stopBtn.Font = New-Object System.Drawing.Font("Segoe UI", 8.5, [System.Drawing.FontStyle]::Bold)
$stopBtn.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$stopBtn.FlatAppearance.BorderSize = 0
$stopBtn.Add_Click({
    [Console]::WriteLine("STOP")
    [Console]::Out.Flush()
    $form.Close()
})

$form.Controls.AddRange(@($dot, $label, $stopBtn))

$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = 1000
$timer.Add_Tick({
    $form.TopMost = $true
})
$timer.Start()

$form.Add_Shown({
    [Console]::WriteLine("READY")
    [Console]::Out.Flush()
})

$form.Add_FormClosing({
    $timer.Stop()
})

[void][System.Windows.Forms.Application]::Run($form)
