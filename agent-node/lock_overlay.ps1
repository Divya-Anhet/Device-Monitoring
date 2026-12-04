param(
    [string]$Message = "This device has been locked by your administrator",
    [string]$SignalFile = ""
)

if ([string]::IsNullOrWhiteSpace($SignalFile)) {
    $SignalFile = Join-Path $PSScriptRoot "unlock.signal"
}

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

[System.Windows.Forms.Application]::EnableVisualStyles()

$script:allowClose = $false
$script:forms = New-Object System.Collections.ArrayList
$script:timeLabels = New-Object System.Collections.ArrayList
$script:screensDirty = $false
$script:lastScreenSignature = ""

function Get-ScreensSignature {
    $screens = [System.Windows.Forms.Screen]::AllScreens
    return (($screens | ForEach-Object { "$($_.DeviceName):$($_.Bounds.X),$($_.Bounds.Y),$($_.Bounds.Width)x$($_.Bounds.Height)" }) -join "|")
}

function New-OverlayFormForScreen {
    param([System.Windows.Forms.Screen]$Screen)

    $form = New-Object System.Windows.Forms.Form
    $form.Text = "DeviceMonitoringLockOverlay"
    $form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::None
    $form.StartPosition = [System.Windows.Forms.FormStartPosition]::Manual
    $form.Bounds = $Screen.Bounds
    $form.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
    $form.ForeColor = [System.Drawing.Color]::White
    $form.TopMost = $true
    $form.ShowInTaskbar = $false
    $form.KeyPreview = $true
    $form.Cursor = [System.Windows.Forms.Cursors]::Arrow

    $layout = New-Object System.Windows.Forms.TableLayoutPanel
    $layout.Dock = [System.Windows.Forms.DockStyle]::Fill
    $layout.ColumnCount = 1
    $layout.RowCount = 5
    $layout.BackColor = [System.Drawing.Color]::Transparent
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::Percent, 35)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::Percent, 45)))

    $titleLabel = New-Object System.Windows.Forms.Label
    $titleLabel.Text = "Device Locked"
    $titleLabel.Font = New-Object System.Drawing.Font("Segoe UI", 36, [System.Drawing.FontStyle]::Bold)
    $titleLabel.ForeColor = [System.Drawing.Color]::FromArgb(248, 250, 252)
    $titleLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $titleLabel.AutoSize = $true
    $titleLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $titleLabel.Padding = New-Object System.Windows.Forms.Padding(0, 0, 0, 12)

    $msgLabel = New-Object System.Windows.Forms.Label
    $msgLabel.Text = $Message
    $msgLabel.Font = New-Object System.Drawing.Font("Segoe UI", 16, [System.Drawing.FontStyle]::Regular)
    $msgLabel.ForeColor = [System.Drawing.Color]::FromArgb(203, 213, 225)
    $msgLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $msgLabel.MaximumSize = New-Object System.Drawing.Size([Math]::Max(400, [int]($Screen.Bounds.Width * 0.7)), 0)
    $msgLabel.AutoSize = $true
    $msgLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $msgLabel.Padding = New-Object System.Windows.Forms.Padding(16, 0, 16, 20)

    $timeLabel = New-Object System.Windows.Forms.Label
    $timeLabel.Text = (Get-Date -Format "dddd, MMMM dd, yyyy HH:mm:ss")
    $timeLabel.Font = New-Object System.Drawing.Font("Segoe UI", 13, [System.Drawing.FontStyle]::Regular)
    $timeLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $timeLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $timeLabel.AutoSize = $true
    $timeLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None

    $layout.Controls.Add($titleLabel, 0, 1)
    $layout.Controls.Add($msgLabel, 0, 2)
    $layout.Controls.Add($timeLabel, 0, 3)
    $form.Controls.Add($layout)

    $form.Add_FormClosing({
        param($sender, $e)
        if (-not $script:allowClose) {
            $e.Cancel = $true
        }
    })

    $form.Add_KeyDown({
        param($sender, $e)
        $e.Handled = $true
        $e.SuppressKeyPress = $true
    })

    $null = $script:timeLabels.Add($timeLabel)
    return $form
}

function Sync-OverlayScreens {
    $screens = [System.Windows.Forms.Screen]::AllScreens
    if ($screens.Count -eq 0) { return }

    # Ensure we have forms matching screens (skip recreating primary index 0 to keep Application.Run alive)
    if ($script:forms.Count -gt 0) {
        $primary = $script:forms[0]
        $primary.Bounds = $screens[0].Bounds
        $primary.TopMost = $true
    }

    for ($i = $script:forms.Count - 1; $i -ge 1; $i--) {
        $oldForm = $script:forms[$i]
        $script:forms.RemoveAt($i)
        $script:allowClose = $true
        try { $oldForm.Close(); $oldForm.Dispose() } catch {}
        $script:allowClose = $false
    }

    for ($i = 1; $i -lt $screens.Count; $i++) {
        $secondary = New-OverlayFormForScreen -Screen $screens[$i]
        $null = $script:forms.Add($secondary)
        $secondary.Show()
    }

    $script:lastScreenSignature = Get-ScreensSignature
}

$allScreens = [System.Windows.Forms.Screen]::AllScreens
$primaryForm = New-OverlayFormForScreen -Screen $allScreens[0]
$null = $script:forms.Add($primaryForm)

for ($i = 1; $i -lt $allScreens.Count; $i++) {
    $secForm = New-OverlayFormForScreen -Screen $allScreens[$i]
    $null = $script:forms.Add($secForm)
    $secForm.Show()
}
$script:lastScreenSignature = Get-ScreensSignature

$displayChangedHandler = [Microsoft.Win32.DisplaySettingsChangedEventHandler]{
    $script:screensDirty = $true
}
[Microsoft.Win32.SystemEvents]::add_DisplaySettingsChanged($displayChangedHandler)

$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = 500
$timer.Add_Tick({
    if ($SignalFile -and (Test-Path -LiteralPath $SignalFile)) {
        $script:allowClose = $true
        $timer.Stop()
        try { [Microsoft.Win32.SystemEvents]::remove_DisplaySettingsChanged($displayChangedHandler) } catch {}
        foreach ($f in @($script:forms)) {
            try { $f.Close() } catch {}
        }
        [System.Windows.Forms.Application]::Exit()
        return
    }

    $currentSignature = Get-ScreensSignature
    if ($script:screensDirty -or $currentSignature -ne $script:lastScreenSignature) {
        $script:screensDirty = $false
        Sync-OverlayScreens
    }

    $nowText = Get-Date -Format "dddd, MMMM dd, yyyy HH:mm:ss"
    foreach ($lbl in @($script:timeLabels)) {
        if (-not $lbl.IsDisposed) {
            $lbl.Text = $nowText
        }
    }

    $screens = [System.Windows.Forms.Screen]::AllScreens
    for ($i = 0; $i -lt $script:forms.Count; $i++) {
        $f = $script:forms[$i]
        if (-not $f.IsDisposed) {
            if ($i -lt $screens.Count) {
                $f.Bounds = $screens[$i].Bounds
            }
            $f.WindowState = [System.Windows.Forms.FormWindowState]::Normal
            $f.TopMost = $true
            $f.BringToFront()
        }
    }
    if (-not $primaryForm.IsDisposed) {
        $primaryForm.Activate()
    }
})
$timer.Start()

try {
    [System.Windows.Forms.Application]::Run($primaryForm)
} finally {
    $timer.Stop()
    try { [Microsoft.Win32.SystemEvents]::remove_DisplaySettingsChanged($displayChangedHandler) } catch {}
}
