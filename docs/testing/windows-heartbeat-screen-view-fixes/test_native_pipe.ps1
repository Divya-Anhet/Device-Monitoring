
# Verifies the compiled service with a private pipe and a synthetic child.
param([string]$Archive)

$ErrorActionPreference='Stop'
$root=(Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
$work=Join-Path ([IO.Path]::GetTempPath()) ('dm-gap-pipe-' + [guid]::NewGuid().ToString('N'))
$null=New-Item -ItemType Directory -Path $work
Add-Type -AssemblyName System.IO.Compression.FileSystem


if (!$Archive) { $Archive = Join-Path $root 'dist\device-agent-20261231-0917-svc4-g20-g21-windows-x64-upgrade.zip' }
$zip=[IO.Compression.ZipFile]::OpenRead((Resolve-Path -LiteralPath $Archive).Path)
try {
    foreach ($name in 'DeviceAgentService.exe','node.exe') {
        [IO.Compression.ZipFileExtensions]::ExtractToFile($zip.GetEntry($name),(Join-Path $work $name))
    }
    [IO.File]::WriteAllText((Join-Path $work 'agent.js'),@'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const readline = require('node:readline');
fs.writeFileSync('ready', 'yes');
readline.createInterface({ input: process.stdin }).on('line', line => {
  if (!line.startsWith('9\t')) return;
  const msg = JSON.parse(line.slice(2));
  fs.writeFileSync('observed.txt', JSON.stringify({session: msg.session_id, split: msg.text.charCodeAt(65535 - msg.prefixLength), length: msg.text.length}));
  assert.equal(msg.session_id, 9);
  assert.equal(msg.text, 'a'.repeat(65535 - msg.prefixLength) + String.fromCharCode(233) + 'b'.repeat(65536));
  process.stdout.write('@@IPC_OUT@@{"type":"screen_frame_result","session_id":9,"frame_id":1}\n');
  setTimeout(() => process.exit(78), 500);
});
'@)
    $harness=@'
using System;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Reflection;
using System.Text;
using System.Threading;
using DeviceAgentService;

public static class NamedPipeRelayFixture
{
    private static object Invoke(AgentService svc, string name, params object[] args)
    {
        return typeof(AgentService).GetMethod(name, BindingFlags.Instance | BindingFlags.NonPublic).Invoke(svc, args);
    }

    public static int Main(string[] args)
    {
        string fixture = args[0];
        string name = "DeviceAgentRegression_" + Guid.NewGuid().ToString("N");
        int pid = Process.GetCurrentProcess().Id;
        using (var svc = new AgentService(fixture, fixture, @"\\.\pipe\" + name))
        {
            svc.RegisterAllowedHelperPid(pid, 9);
            var node = new Thread(() => Invoke(svc, "RunNodeAgentLoop")) { IsBackground = true };
            var pipe = new Thread(() => Invoke(svc, "RunPipeServerLoop")) { IsBackground = true };
            node.Start();
            try
            {
                var wait = Stopwatch.StartNew();
                while (!File.Exists(Path.Combine(fixture, "ready")) && wait.ElapsedMilliseconds < 30000)
                    Thread.Sleep(25);
                if (!File.Exists(Path.Combine(fixture, "ready"))) throw new Exception("Fixture child never became ready");
                pipe.Start();
                using (var client = new NamedPipeClientStream(".", name, PipeDirection.InOut, PipeOptions.Asynchronous))
                {
                    client.Connect(15000);
                    const string format = "{{\"type\":\"screen_frame\",\"session_id\":9,\"prefixLength\":{0},\"text\":\"";
                    string prefix = String.Format(format, String.Format(format, 99).Length);
                    var line = Encoding.UTF8.GetBytes(prefix + new string('a', 65535 - prefix.Length) +
                        "\u00e9" + new string('b', 65536) + "\"}\n");
                    client.Write(line, 0, 65536);
                    client.Write(line, 65536, line.Length - 65536);
                    client.Flush();
                    using (var reader = new StreamReader(client))
                    {
                        var reply = reader.ReadLineAsync();
                        if (!reply.Wait(12000) || reply.Result == null || !reply.Result.Contains("\"frame_id\":1"))
                            throw new Exception("No targeted acknowledgment through the native pipe");
                    }
                }
                if (!node.Join(5000)) throw new Exception("Fixture wrapper did not finish");
                Console.WriteLine("PASS compiled native pipe: authenticated session tagging, split UTF-8 128 KiB message, and targeted acknowledgment.");
                return 0;
            }
            finally
            {
                svc.UnregisterAllowedHelperPid(pid);
                Invoke(svc, "StopInternal", "fixture");
            }
        }
    }
}
'@
    $harnessPath=Join-Path $work 'NativePipeRelayFixture.cs'
    $fixtureExe=Join-Path $work 'NativePipeRelayFixture.exe'
    [IO.File]::WriteAllText($harnessPath,$harness)
    $assembly=Join-Path $work 'DeviceAgentService.exe'
    $csc=Get-ChildItem 'C:\Windows\Microsoft.NET\Framework64' -Recurse -Filter 'csc.exe' |
     Sort-Object FullName -Descending | Select-Object -First 1 -ExpandProperty FullName
    & $csc /nologo /target:exe /r:System.ServiceProcess.dll "/r:$assembly" "/out:$fixtureExe" $harnessPath
    if ($LASTEXITCODE -ne 0) { throw "Fixture compilation failed ($LASTEXITCODE)" }

    & $fixtureExe $work
    if ($LASTEXITCODE -ne 0) {
        foreach ($file in @('observed.txt','service.log')) {
            $diagnostic=Join-Path $work $file
            if (Test-Path -LiteralPath $diagnostic) { Get-Content -LiteralPath $diagnostic }
        }
        throw "Fixture execution failed ($LASTEXITCODE)"
    }
} finally {
    $zip.Dispose()
    if ($work -match '[\\/]dm-gap-pipe-[0-9a-f]{32}$' -and [IO.Path]::GetFullPath($work) -eq $work) {
        Remove-Item -LiteralPath $work -Recurse -Force
    }
}
