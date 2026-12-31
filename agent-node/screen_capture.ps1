param(
    [string]$OutputPath = ""
)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

# A LogonUI process in a different Windows session does not describe this
# helper's desktop. Require the local interactive input desktop before capture.
if ([Diagnostics.Process]::GetCurrentProcess().SessionId -eq 0) { exit 2 }
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.Text;

public static class DeviceAgentCaptureDesktop
{
    [DllImport("user32.dll", SetLastError = true)]
    private static extern IntPtr OpenInputDesktop(uint flags, bool inherit, uint access);
    [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool GetUserObjectInformation(IntPtr obj, int index, StringBuilder buffer, uint length, out uint needed);
    [DllImport("user32.dll")]
    private static extern bool CloseDesktop(IntPtr desktop);
    [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode)]
    private static extern bool WTSQuerySessionInformation(IntPtr server, int sessionId, int infoClass,
        out IntPtr buffer, out int bytes);
    [DllImport("wtsapi32.dll")]
    private static extern void WTSFreeMemory(IntPtr memory);

    private static bool IsActiveSession()
    {
        IntPtr buffer;
        int bytes;
        const int WTSConnectState = 8;
        const int WTSActive = 0;
        int sessionId = System.Diagnostics.Process.GetCurrentProcess().SessionId;
        if (sessionId == 0 || !WTSQuerySessionInformation(IntPtr.Zero, sessionId, WTSConnectState, out buffer, out bytes))
            return false;
        try { return bytes >= 4 && Marshal.ReadInt32(buffer) == WTSActive; }
        finally { WTSFreeMemory(buffer); }
    }

    public static bool IsDefaultInputDesktop()
    {
        if (!IsActiveSession()) return false;
        IntPtr desktop = OpenInputDesktop(0, false, 0x0001);
        if (desktop == IntPtr.Zero) return false;
        try
        {
            var name = new StringBuilder(128);
            uint needed;
            return GetUserObjectInformation(desktop, 2, name, 256, out needed)
                && String.Equals(name.ToString(), "Default", StringComparison.OrdinalIgnoreCase);
        }
        finally { CloseDesktop(desktop); }
    }
}
'@
if (-not [DeviceAgentCaptureDesktop]::IsDefaultInputDesktop()) { exit 2 }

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
    $ratio = [Math]::Min(1280 / [double]$rawBitmap.Width, 960 / [double]$rawBitmap.Height)
    if ($ratio -lt 1) {
        $newWidth = [Math]::Max(1, [int][Math]::Round($rawBitmap.Width * $ratio))
        $newHeight = [Math]::Max(1, [int][Math]::Round($rawBitmap.Height * $ratio))
        $scaledBitmap = New-Object System.Drawing.Bitmap($newWidth, $newHeight)
        $scaledGraphics = [System.Drawing.Graphics]::FromImage($scaledBitmap)
        $scaledGraphics.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $scaledGraphics.DrawImage($rawBitmap, 0, 0, $newWidth, $newHeight)
        $targetBitmap = $scaledBitmap
    }

    $jpegCodec = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object { $_.MimeType -eq 'image/jpeg' } | Select-Object -First 1
    $encoderParams = New-Object System.Drawing.Imaging.EncoderParameters(1)
    $encoderParams.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter([System.Drawing.Imaging.Encoder]::Quality, 60L)

    if (-not [DeviceAgentCaptureDesktop]::IsDefaultInputDesktop()) { exit 2 }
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
