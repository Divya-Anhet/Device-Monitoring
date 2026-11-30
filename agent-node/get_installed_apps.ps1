# get_installed_apps.ps1 - Read Uninstall registry keys (64-bit, 32-bit, HKCU)
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$regPaths = @(
    "HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*",
    "HKLM:\Software\Wow6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*",
    "HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*"
)

$apps = @()

foreach ($path in $regPaths) {
    try {
        Get-ItemProperty $path -ErrorAction SilentlyContinue | ForEach-Object {
            $name = $_.DisplayName
            if ($name -and $name.Trim() -ne "" -and -not $_.SystemComponent) {
                $version = if ($_.DisplayVersion) { [string]$_.DisplayVersion } else { $null }
                $publisher = if ($_.Publisher) { [string]$_.Publisher } else { $null }
                
                # Format install date (often YYYYMMDD in registry)
                $rawDate = $_.InstallDate
                $installDate = $null
                if ($rawDate -match '^\d{8}$') {
                    try {
                        $installDate = [DateTime]::ParseExact($rawDate, "yyyyMMdd", $null).ToString("yyyy-MM-dd")
                    } catch {}
                }

                # Estimated size in MB
                $size = if ($_.EstimatedSize) { "$([Math]::Round($_.EstimatedSize / 1024, 1)) MB" } else { $null }

                $apps += [PSCustomObject]@{
                    name = $name.Trim()
                    version = $version
                    publisher = $publisher
                    installed_at = $installDate
                    size = $size
                }
            }
        }
    } catch {}
}

# Deduplicate by app name
$uniqueApps = $apps | Group-Object name | ForEach-Object { $_.Group[0] }

$uniqueApps | ConvertTo-Json -Compress
