param(
    [string]$OutputPath = ""
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

# Do not capture when Windows lock screen (LogonUI) is active
$logonUi = Get-Process -Name "LogonUI" -ErrorAction SilentlyContinue
if ($logonUi) {
    exit 2
}

$virtualScreen = [System.Windows.Forms.SystemInformation]::VirtualScreen
if ($virtualScreen.Width -le 0 -or $virtualScreen.Height -le 0) {
    exit 1
}

$rawBitmap = $null
$rawGraphics = $null
$scaledBitmap = $null
$scaledGraphics = $null
$memoryStream = $null

try {
    $rawBitmap = New-Object System.Drawing.Bitmap($virtualScreen.Width, $virtualScreen.Height, [System.Drawing.Imaging.PixelFormat]::Format24bppRgb)
    $rawGraphics = [System.Drawing.Graphics]::FromImage($rawBitmap)
    $rawGraphics.CopyFromScreen($virtualScreen.X, $virtualScreen.Y, 0, 0, $rawBitmap.Size, [System.Drawing.CopyPixelOperation]::SourceCopy)

    $targetBitmap = $rawBitmap
    $maxWidth = 1280
    if ($rawBitmap.Width -gt $maxWidth) {
        $ratio = $maxWidth / [double]$rawBitmap.Width
        $newHeight = [Math]::Max(1, [int][Math]::Round($rawBitmap.Height * $ratio))
        $scaledBitmap = New-Object System.Drawing.Bitmap($maxWidth, $newHeight)
        $scaledGraphics = [System.Drawing.Graphics]::FromImage($scaledBitmap)
        $scaledGraphics.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $scaledGraphics.DrawImage($rawBitmap, 0, 0, $maxWidth, $newHeight)
        $targetBitmap = $scaledBitmap
    }

    $jpegCodec = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object { $_.MimeType -eq 'image/jpeg' } | Select-Object -First 1
    $encoderParams = New-Object System.Drawing.Imaging.EncoderParameters(1)
    $encoderParams.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter([System.Drawing.Imaging.Encoder]::Quality, 60L)

    if (-not [string]::IsNullOrWhiteSpace($OutputPath)) {
        $targetBitmap.Save($OutputPath, $jpegCodec, $encoderParams)
    } else {
        $memoryStream = New-Object System.IO.MemoryStream
        $targetBitmap.Save($memoryStream, $jpegCodec, $encoderParams)
        [Console]::WriteLine([Convert]::ToBase64String($memoryStream.ToArray()))
    }
}
catch {
    exit 1
}
finally {
    if ($memoryStream) { $memoryStream.Dispose() }
    if ($scaledGraphics) { $scaledGraphics.Dispose() }
    if ($scaledBitmap) { $scaledBitmap.Dispose() }
    if ($rawGraphics) { $rawGraphics.Dispose() }
    if ($rawBitmap) { $rawBitmap.Dispose() }
}
