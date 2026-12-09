param(
    [string]$Message = "This device has been locked by your administrator",
    [string]$SignalFile = "",
    [string]$IpcUrl = "",
    [string]$IpcToken = ""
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
$script:verifyInFlight = $false
$script:lastShowOfflineUnlock = $false
$script:ipcFailureCount = 0
$script:ipcReconnectingShown = $false

# Primary UI controls
$script:titleLabel = $null
$script:msgLabel = $null
$script:onlineNoticeLabel = $null
$script:cardPanel = $null
$script:reenrollLabel = $null
$script:challengeCaption = $null
$script:challengeLabel = $null
$script:codeBox = $null
$script:verifyBtn = $null
$script:statusLabel = $null

function Get-ScreensSignature {
    $screens = [System.Windows.Forms.Screen]::AllScreens
    return (($screens | ForEach-Object { "$($_.DeviceName):$($_.Bounds.X),$($_.Bounds.Y),$($_.Bounds.Width)x$($_.Bounds.Height)" }) -join "|")
}

function Invoke-IpcRequest {
    param(
        [string]$Method,
        [string]$Path,
        [string]$JsonBody = "",
        [int]$TimeoutMs = 1500
    )
    if ([string]::IsNullOrWhiteSpace($IpcUrl)) { return $null }
    try {
        $req = [System.Net.HttpWebRequest]::Create("$IpcUrl$Path")
        $req.Method = $Method
        $req.Timeout = $TimeoutMs
        $req.ReadWriteTimeout = $TimeoutMs
        $req.Headers.Add("X-Agent-Ipc-Token", $IpcToken)
        if ($Method -eq "POST") {
            $req.ContentType = "application/json; charset=utf-8"
            $bytes = [System.Text.Encoding]::UTF8.GetBytes($JsonBody)
            $req.ContentLength = $bytes.Length
            $stream = $req.GetRequestStream()
            $stream.Write($bytes, 0, $bytes.Length)
            $stream.Close()
        }
        $resp = $req.GetResponse()
        $reader = New-Object System.IO.StreamReader($resp.GetResponseStream(), [System.Text.Encoding]::UTF8)
        $text = $reader.ReadToEnd()
        $reader.Close()
        $resp.Close()
        return ($text | ConvertFrom-Json)
    } catch {
        return $null
    }
}

function Apply-OverlayState {
    param($State)
    if ($null -eq $State) { return }

    if ($script:titleLabel -and -not $script:titleLabel.IsDisposed -and $State.lock_title) {
        if ($script:titleLabel.Text -ne $State.lock_title) {
            $script:titleLabel.Text = $State.lock_title
        }
    }
    if ($script:msgLabel -and -not $script:msgLabel.IsDisposed -and $State.lock_message) {
        if ($script:msgLabel.Text -ne $State.lock_message) {
            $script:msgLabel.Text = $State.lock_message
        }
    }

    $showOfflineUnlock = [bool]$State.show_offline_unlock
    if (-not $showOfflineUnlock) {
        $script:lastShowOfflineUnlock = $false
        if ($script:cardPanel) { $script:cardPanel.Visible = $false }
        if ($script:onlineNoticeLabel) {
            if ($State.online_notice) {
                $script:onlineNoticeLabel.Text = $State.online_notice
            }
            $script:onlineNoticeLabel.Visible = $true
        }
        return
    }

    if ($script:onlineNoticeLabel) { $script:onlineNoticeLabel.Visible = $false }
    if ($script:cardPanel) { $script:cardPanel.Visible = $true }

    $hasSecret = [bool]$State.has_secret
    if (-not $hasSecret) {
        $script:lastShowOfflineUnlock = $false
        if ($script:reenrollLabel) { $script:reenrollLabel.Visible = $true }
        if ($script:challengeCaption) { $script:challengeCaption.Visible = $false }
        if ($script:challengeLabel) { $script:challengeLabel.Visible = $false }
        if ($script:codeBox) { $script:codeBox.Visible = $false }
        if ($script:verifyBtn) { $script:verifyBtn.Visible = $false }
    } else {
        if ($script:reenrollLabel) { $script:reenrollLabel.Visible = $false }
        if ($script:challengeCaption) { $script:challengeCaption.Visible = $true }
        if ($script:challengeLabel) {
            $script:challengeLabel.Visible = $true
            if ($State.challenge -and $script:challengeLabel.Text -ne $State.challenge) {
                $script:challengeLabel.Text = $State.challenge
            }
        }
        if ($script:codeBox) { $script:codeBox.Visible = $true }
        if ($script:verifyBtn) { $script:verifyBtn.Visible = $true }

        $lockoutSec = [int]$State.lockout_remaining_seconds
        if ($lockoutSec -gt 0) {
            if ($script:codeBox) { $script:codeBox.Enabled = $false }
            if ($script:verifyBtn) { $script:verifyBtn.Enabled = $false }
            if ($script:statusLabel) {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
                $script:statusLabel.Text = "Too many wrong attempts. Try again in ${lockoutSec}s."
            }
        } elseif (-not $script:verifyInFlight) {
            if ($script:codeBox) { $script:codeBox.Enabled = $true }
            if ($script:verifyBtn) { $script:verifyBtn.Enabled = $true }
            if ($script:statusLabel -and $State.status_message) {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
                $script:statusLabel.Text = $State.status_message
            }
        }

        if (-not $script:lastShowOfflineUnlock) {
            $script:lastShowOfflineUnlock = $true
            if ($script:codeBox -and -not $script:codeBox.IsDisposed -and $script:codeBox.Visible -and $script:codeBox.Enabled) {
                $null = $script:codeBox.Focus()
            }
        }
    }
}

function Submit-OfflineUnlock {
    if ($script:verifyInFlight) { return }
    if (-not $script:codeBox -or $script:codeBox.IsDisposed) { return }
    if ([string]::IsNullOrWhiteSpace($IpcUrl)) { return }

    $codeText = $script:codeBox.Text.Trim()
    $script:verifyInFlight = $true
    $script:verifyBtn.Enabled = $false
    $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $script:statusLabel.Text = "Verifying..."

    $worker = New-Object System.ComponentModel.BackgroundWorker
    $worker.Add_DoWork({
        param($s, $e)
        $body = (@{ code = $e.Argument } | ConvertTo-Json -Compress)
        $e.Result = Invoke-IpcRequest -Method "POST" -Path "/verify" -JsonBody $body -TimeoutMs 6000
    })
    $worker.Add_RunWorkerCompleted({
        param($s, $e)
        $script:verifyInFlight = $false
        $res = $e.Result
        if ($null -eq $res) {
            if (-not $script:verifyBtn.IsDisposed) { $script:verifyBtn.Enabled = $true }
            if (-not $script:statusLabel.IsDisposed) {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
                $script:statusLabel.Text = "Agent IPC unavailable. Retry shortly."
            }
            return
        }

        if (-not $script:codeBox.IsDisposed -and (-not $res.ok) -and $res.reason -ne "validation_error") {
            $script:codeBox.Text = ""
        }
        if ($res.state) {
            Apply-OverlayState -State $res.state
        }
        if (-not $script:statusLabel.IsDisposed -and $res.message) {
            if ($res.ok) {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(134, 239, 172)
            } else {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
            }
            $script:statusLabel.Text = $res.message
        }
    })
    $worker.RunWorkerAsync($codeText)
}

function New-SecondaryOverlayForm {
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

    $lbl = New-Object System.Windows.Forms.Label
    $lbl.Dock = [System.Windows.Forms.DockStyle]::Fill
    $lbl.Text = "ORGANIZATION MANAGED DEVICE`r`n`r`nDevice Locked`r`nUse primary monitor for offline unlock."
    $lbl.Font = New-Object System.Drawing.Font("Segoe UI", 18, [System.Drawing.FontStyle]::Bold)
    $lbl.ForeColor = [System.Drawing.Color]::FromArgb(203, 213, 225)
    $lbl.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $form.Controls.Add($lbl)

    $form.Add_FormClosing({
        param($sender, $e)
        if (-not $script:allowClose) { $e.Cancel = $true }
    })
    $form.Add_KeyDown({
        param($sender, $e)
        $e.Handled = $true
        $e.SuppressKeyPress = $true
    })
    return $form
}

function New-PrimaryOverlayForm {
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
    $layout.RowCount = 8
    $layout.BackColor = [System.Drawing.Color]::Transparent
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::Percent, 20)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::AutoSize)))
    $null = $layout.RowStyles.Add((New-Object System.Windows.Forms.RowStyle([System.Windows.Forms.SizeType]::Percent, 25)))

    $orgLabel = New-Object System.Windows.Forms.Label
    $orgLabel.Text = "ORGANIZATION MANAGED DEVICE"
    $orgLabel.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Bold)
    $orgLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $orgLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $orgLabel.AutoSize = $true
    $orgLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $orgLabel.Padding = New-Object System.Windows.Forms.Padding(0, 0, 0, 8)

    $titleLabel = New-Object System.Windows.Forms.Label
    $titleLabel.Text = "Device Locked by Administrator"
    $titleLabel.Font = New-Object System.Drawing.Font("Segoe UI", 30, [System.Drawing.FontStyle]::Bold)
    $titleLabel.ForeColor = [System.Drawing.Color]::FromArgb(248, 250, 252)
    $titleLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $titleLabel.AutoSize = $true
    $titleLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $titleLabel.Padding = New-Object System.Windows.Forms.Padding(0, 0, 0, 10)
    $script:titleLabel = $titleLabel

    $msgLabel = New-Object System.Windows.Forms.Label
    $msgLabel.Text = $Message
    $msgLabel.Font = New-Object System.Drawing.Font("Segoe UI", 15, [System.Drawing.FontStyle]::Regular)
    $msgLabel.ForeColor = [System.Drawing.Color]::FromArgb(203, 213, 225)
    $msgLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $msgLabel.MaximumSize = New-Object System.Drawing.Size([Math]::Max(440, [int]($Screen.Bounds.Width * 0.7)), 0)
    $msgLabel.AutoSize = $true
    $msgLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $msgLabel.Padding = New-Object System.Windows.Forms.Padding(16, 0, 16, 20)
    $script:msgLabel = $msgLabel

    $onlineNoticeLabel = New-Object System.Windows.Forms.Label
    $onlineNoticeLabel.Text = "Device is online. Ask your administrator to unlock from the dashboard."
    $onlineNoticeLabel.Font = New-Object System.Drawing.Font("Segoe UI", 12, [System.Drawing.FontStyle]::Regular)
    $onlineNoticeLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $onlineNoticeLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $onlineNoticeLabel.MaximumSize = New-Object System.Drawing.Size([Math]::Max(440, [int]($Screen.Bounds.Width * 0.7)), 0)
    $onlineNoticeLabel.AutoSize = $true
    $onlineNoticeLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $onlineNoticeLabel.Padding = New-Object System.Windows.Forms.Padding(16, 0, 16, 12)
    $onlineNoticeLabel.Visible = $false
    $script:onlineNoticeLabel = $onlineNoticeLabel

    # Offline Unlock Card
    $card = New-Object System.Windows.Forms.TableLayoutPanel
    $card.ColumnCount = 1
    $card.AutoSize = $true
    $card.BackColor = [System.Drawing.Color]::FromArgb(30, 41, 59)
    $card.Padding = New-Object System.Windows.Forms.Padding(28, 22, 28, 22)
    $card.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $card.MinimumSize = New-Object System.Drawing.Size(440, 10)
    $card.Visible = $false
    $script:cardPanel = $card

    $cardTitle = New-Object System.Windows.Forms.Label
    $cardTitle.Text = "Offline Administrator Unlock"
    $cardTitle.Font = New-Object System.Drawing.Font("Segoe UI", 14, [System.Drawing.FontStyle]::Bold)
    $cardTitle.ForeColor = [System.Drawing.Color]::White
    $cardTitle.AutoSize = $true
    $cardTitle.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $cardTitle.Padding = New-Object System.Windows.Forms.Padding(0, 0, 0, 10)

    $reenrollLabel = New-Object System.Windows.Forms.Label
    $reenrollLabel.Text = "Offline unlock unavailable - re-enroll required.`r`nConnect to the server or contact IT support."
    $reenrollLabel.Font = New-Object System.Drawing.Font("Segoe UI", 12, [System.Drawing.FontStyle]::Regular)
    $reenrollLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
    $reenrollLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $reenrollLabel.AutoSize = $true
    $reenrollLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $reenrollLabel.Padding = New-Object System.Windows.Forms.Padding(0, 8, 0, 8)
    $reenrollLabel.Visible = $false
    $script:reenrollLabel = $reenrollLabel

    $challengeCaption = New-Object System.Windows.Forms.Label
    $challengeCaption.Text = "Challenge Code (give to IT Admin)"
    $challengeCaption.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Regular)
    $challengeCaption.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $challengeCaption.AutoSize = $true
    $challengeCaption.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $script:challengeCaption = $challengeCaption

    $challengeLabel = New-Object System.Windows.Forms.Label
    $challengeLabel.Text = "------"
    $challengeLabel.Font = New-Object System.Drawing.Font("Consolas", 28, [System.Drawing.FontStyle]::Bold)
    $challengeLabel.ForeColor = [System.Drawing.Color]::FromArgb(56, 189, 248)
    $challengeLabel.AutoSize = $true
    $challengeLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $challengeLabel.Padding = New-Object System.Windows.Forms.Padding(0, 2, 0, 12)
    $script:challengeLabel = $challengeLabel

    $codeBox = New-Object System.Windows.Forms.TextBox
    $codeBox.Font = New-Object System.Drawing.Font("Consolas", 18, [System.Drawing.FontStyle]::Bold)
    $codeBox.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
    $codeBox.ForeColor = [System.Drawing.Color]::White
    $codeBox.BorderStyle = [System.Windows.Forms.BorderStyle]::FixedSingle
    $codeBox.TextAlign = [System.Windows.Forms.HorizontalAlignment]::Center
    $codeBox.MaxLength = 8
    $codeBox.Width = 300
    $codeBox.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $script:codeBox = $codeBox

    $verifyBtn = New-Object System.Windows.Forms.Button
    $verifyBtn.Text = "Verify && Unlock"
    $verifyBtn.Font = New-Object System.Drawing.Font("Segoe UI", 12, [System.Drawing.FontStyle]::Bold)
    $verifyBtn.BackColor = [System.Drawing.Color]::FromArgb(37, 99, 235)
    $verifyBtn.ForeColor = [System.Drawing.Color]::White
    $verifyBtn.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
    $verifyBtn.FlatAppearance.BorderSize = 0
    $verifyBtn.Width = 300
    $verifyBtn.Height = 40
    $verifyBtn.Margin = New-Object System.Windows.Forms.Padding(0, 12, 0, 6)
    $verifyBtn.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $verifyBtn.Add_Click({ Submit-OfflineUnlock })
    $script:verifyBtn = $verifyBtn

    $statusLabel = New-Object System.Windows.Forms.Label
    $statusLabel.Text = ""
    $statusLabel.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Regular)
    $statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(252, 165, 165)
    $statusLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $statusLabel.MaximumSize = New-Object System.Drawing.Size(380, 0)
    $statusLabel.AutoSize = $true
    $statusLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $statusLabel.Padding = New-Object System.Windows.Forms.Padding(0, 6, 0, 0)
    $script:statusLabel = $statusLabel

    $null = $card.Controls.Add($cardTitle)
    $null = $card.Controls.Add($reenrollLabel)
    $null = $card.Controls.Add($challengeCaption)
    $null = $card.Controls.Add($challengeLabel)
    $null = $card.Controls.Add($codeBox)
    $null = $card.Controls.Add($verifyBtn)
    $null = $card.Controls.Add($statusLabel)

    $timeLabel = New-Object System.Windows.Forms.Label
    $timeLabel.Text = "$(Get-Date -Format 'dddd, MMMM dd, yyyy HH:mm:ss')  |  Managed by your organization"
    $timeLabel.Font = New-Object System.Drawing.Font("Segoe UI", 11, [System.Drawing.FontStyle]::Regular)
    $timeLabel.ForeColor = [System.Drawing.Color]::FromArgb(148, 163, 184)
    $timeLabel.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
    $timeLabel.AutoSize = $true
    $timeLabel.Anchor = [System.Windows.Forms.AnchorStyles]::None
    $timeLabel.Padding = New-Object System.Windows.Forms.Padding(0, 18, 0, 0)

    $layout.Controls.Add($orgLabel, 0, 1)
    $layout.Controls.Add($titleLabel, 0, 2)
    $layout.Controls.Add($msgLabel, 0, 3)
    $layout.Controls.Add($onlineNoticeLabel, 0, 4)
    $layout.Controls.Add($card, 0, 5)
    $layout.Controls.Add($timeLabel, 0, 6)
    $form.Controls.Add($layout)

    $form.Add_FormClosing({
        param($sender, $e)
        if (-not $script:allowClose) {
            $e.Cancel = $true
        }
    })

    $form.Add_KeyDown({
        param($sender, $e)
        $activeCtrl = if ($sender -and $sender.ActiveControl) { $sender.ActiveControl } else { $null }
        $cardVisible = ($script:cardPanel -and $script:cardPanel.Visible)
        $boxReady = ($cardVisible -and $script:codeBox -and $script:codeBox.Visible -and $script:codeBox.Enabled)
        $activeIsBox = ($boxReady -and $activeCtrl -eq $script:codeBox)
        $activeIsVerifyBtn = ($cardVisible -and $script:verifyBtn -and $script:verifyBtn.Visible -and $script:verifyBtn.Enabled -and $activeCtrl -eq $script:verifyBtn)

        if ($boxReady -and $e.KeyCode -eq [System.Windows.Forms.Keys]::Tab -and -not $e.Alt -and -not $e.Control) {
            if ($activeIsBox -and $script:verifyBtn -and $script:verifyBtn.Visible -and $script:verifyBtn.Enabled) {
                $null = $script:verifyBtn.Focus()
            } else {
                $null = $script:codeBox.Focus()
            }
            $e.Handled = $true
            $e.SuppressKeyPress = $true
            return
        }

        if ($activeIsBox -or $activeIsVerifyBtn) {
            if ($e.KeyCode -eq [System.Windows.Forms.Keys]::Return -and -not $e.Alt -and -not $e.Control) {
                $e.Handled = $true
                $e.SuppressKeyPress = $true
                Submit-OfflineUnlock
                return
            }
        }

        if ($activeIsBox) {
            $isDigit = (($e.KeyCode -ge [System.Windows.Forms.Keys]::D0 -and $e.KeyCode -le [System.Windows.Forms.Keys]::D9) -and -not $e.Shift -and -not $e.Alt -and -not $e.Control) -or
                       (($e.KeyCode -ge [System.Windows.Forms.Keys]::NumPad0 -and $e.KeyCode -le [System.Windows.Forms.Keys]::NumPad9) -and -not $e.Alt -and -not $e.Control)
            $isEdit = ($e.KeyCode -in @(
                [System.Windows.Forms.Keys]::Back,
                [System.Windows.Forms.Keys]::Delete,
                [System.Windows.Forms.Keys]::Left,
                [System.Windows.Forms.Keys]::Right,
                [System.Windows.Forms.Keys]::Home,
                [System.Windows.Forms.Keys]::End
            )) -and -not $e.Alt -and -not $e.Control
            if ($isDigit -or $isEdit) {
                return
            }
        }
        $e.Handled = $true
        $e.SuppressKeyPress = $true
    })

    $null = $script:timeLabels.Add($timeLabel)
    return $form
}

function Sync-OverlayScreens {
    $screens = [System.Windows.Forms.Screen]::AllScreens
    if ($screens.Count -eq 0) { return }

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
        $secondary = New-SecondaryOverlayForm -Screen $screens[$i]
        $null = $script:forms.Add($secondary)
        $secondary.Show()
    }

    $script:lastScreenSignature = Get-ScreensSignature
}

$allScreens = [System.Windows.Forms.Screen]::AllScreens
$primaryForm = New-PrimaryOverlayForm -Screen $allScreens[0]
$null = $script:forms.Add($primaryForm)

$initialState = Invoke-IpcRequest -Method "GET" -Path "/state" -TimeoutMs 1000
Apply-OverlayState -State $initialState

for ($i = 1; $i -lt $allScreens.Count; $i++) {
    $secForm = New-SecondaryOverlayForm -Screen $allScreens[$i]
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

    $state = Invoke-IpcRequest -Method "GET" -Path "/state" -TimeoutMs 350
    if ($null -eq $state) {
        $script:ipcFailureCount++
        if ($script:ipcFailureCount -ge 6 -and -not $script:verifyInFlight -and $script:statusLabel -and -not $script:statusLabel.IsDisposed) {
            if ([string]::IsNullOrWhiteSpace($script:statusLabel.Text) -or $script:ipcReconnectingShown) {
                $script:statusLabel.ForeColor = [System.Drawing.Color]::FromArgb(251, 191, 36)
                $script:statusLabel.Text = "Reconnecting to agent..."
                $script:ipcReconnectingShown = $true
            }
        }
    } else {
        $script:ipcFailureCount = 0
        if ($script:ipcReconnectingShown -and $script:statusLabel -and -not $script:statusLabel.IsDisposed -and -not $state.status_message) {
            $script:statusLabel.Text = ""
        }
        $script:ipcReconnectingShown = $false
        Apply-OverlayState -State $state
    }

    $nowText = "$(Get-Date -Format 'dddd, MMMM dd, yyyy HH:mm:ss')  |  Managed by your organization"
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
        }
    }
    if (-not $primaryForm.IsDisposed -and [System.Windows.Forms.Form]::ActiveForm -ne $primaryForm) {
        $primaryForm.BringToFront()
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
