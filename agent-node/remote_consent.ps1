param(
    [string]$AdminName = "Administrator"
)

Add-Type -AssemblyName System.Windows.Forms
$result = [System.Windows.Forms.MessageBox]::Show(
    "Admin $AdminName has requested remote control access to this device. Allow remote support via RustDesk?",
    "Remote Control Request",
    [System.Windows.Forms.MessageBoxButtons]::YesNo,
    [System.Windows.Forms.MessageBoxIcon]::Question
)

if ($result -eq [System.Windows.Forms.DialogResult]::Yes) {
    Write-Output "ALLOW"
} else {
    Write-Output "DENY"
}
