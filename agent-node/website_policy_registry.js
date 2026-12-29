const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const browsers = [
  { key: 'Google\\Chrome', exe: 'Google\\Chrome\\Application\\chrome.exe', minimum: 86 },
  { key: 'Microsoft\\Edge', exe: 'Microsoft\\Edge\\Application\\msedge.exe', minimum: 77 },
];
const names = ['URLAllowlist', 'URLBlocklist'];

const inspection = String.raw`
$ErrorActionPreference = 'Stop'
$relative = 'SOFTWARE\Policies\' + $env:WEBSITE_POLICY_KEY
$view = if ([Environment]::Is64BitOperatingSystem) { 'Registry64' } else { 'Registry32' }
$machine = [Microsoft.Win32.RegistryKey]::OpenBaseKey('LocalMachine', $view)
$users = [Microsoft.Win32.RegistryKey]::OpenBaseKey('Users', $view)
function Read-Filter($root, $keyPath) {
    $key = $root.OpenSubKey($keyPath)
    if ($null -eq $key) { return @{} }
    try {
        $values = @{}
        if ($key.SubKeyCount -gt 0) { $values['unexpected_subkey'] = '' }
        foreach ($name in $key.GetValueNames()) {
            if ($key.GetValueKind($name) -ne 'String') { $values[$name] = $null }
            else { $values[$name] = $key.GetValue($name) }
        }
        return $values
    } finally { $key.Dispose() }
}
$output = @{ current = @{}; external = $false }
foreach ($list in @('URLAllowlist', 'URLBlocklist')) {
    $output.current[$list] = Read-Filter $machine "$relative\$list"
    foreach ($sid in $users.GetSubKeyNames()) {
        if ((Read-Filter $users "$sid\$relative\$list").Count -gt 0) { $output.external = $true }
    }
}
$output | ConvertTo-Json -Compress -Depth 5
`;

function inspect(browser) {
  const encoded = Buffer.from(inspection, 'utf16le').toString('base64');
  const result = execFileSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-EncodedCommand', encoded], {
    env: { ...process.env, WEBSITE_POLICY_KEY: browser.key },
    encoding: 'utf8', windowsHide: true, timeout: 10000,
  });
  return JSON.parse(result);
}

function update(browser, list, id, value) {
  const key = 'HKLM\\SOFTWARE\\Policies\\' + browser.key + '\\' + list;
  const view = process.arch === 'ia32' && !process.env.PROCESSOR_ARCHITEW6432 ? '/reg:32' : '/reg:64';
  const args = value === undefined
    ? ['delete', key, '/v', id, '/f', view]
    : ['add', key, '/v', id, '/t', 'REG_SZ', '/d', value, '/f', view];
  execFileSync('reg.exe', args, { windowsHide: true, timeout: 5000, stdio: 'pipe' });
}

function supportedBrowsers() {
  const roots = [process.env.ProgramFiles, process.env['ProgramFiles(x86)']].filter(Boolean);
  return browsers.flatMap(browser => {
    const executable = roots.map(root => path.join(root, browser.exe)).find(filename => fs.existsSync(filename));
    if (!executable) return [];
    const major = Number(execFileSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command',
      '([Diagnostics.FileVersionInfo]::GetVersionInfo($env:WEBSITE_BROWSER_EXE)).FileMajorPart'], {
      env: { ...process.env, WEBSITE_BROWSER_EXE: executable },
      encoding: 'utf8', windowsHide: true, timeout: 5000,
    }).trim());
    return [{ ...browser, supported: Number.isInteger(major) && major >= browser.minimum }];
  });
}

module.exports = { browsers, names, inspect, update, supportedBrowsers };
