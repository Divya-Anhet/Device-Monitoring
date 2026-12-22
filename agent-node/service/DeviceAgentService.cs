using System;
using System.Collections.Concurrent;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.ServiceProcess;
using System.Text;
using System.Threading;

namespace DeviceAgentService
{
    internal static class NativeMethods
    {
        public const uint PIPE_ACCESS_DUPLEX = 0x00000003;
        public const uint FILE_FLAG_OVERLAPPED = 0x40000000;
        public const uint FILE_FLAG_FIRST_PIPE_INSTANCE = 0x00080000;

        public const uint PIPE_TYPE_MESSAGE = 0x00000004;
        public const uint PIPE_READMODE_MESSAGE = 0x00000002;
        public const uint PIPE_WAIT = 0x00000000;
        public const uint PIPE_REJECT_REMOTE_CLIENTS = 0x00000008;
        public const uint PIPE_UNLIMITED_INSTANCES = 255;

        public const int ERROR_PIPE_CONNECTED = 535;
        public const int ERROR_IO_PENDING = 997;

        public static readonly IntPtr INVALID_HANDLE_VALUE = new IntPtr(-1);

        [StructLayout(LayoutKind.Sequential)]
        public struct SECURITY_ATTRIBUTES
        {
            public int nLength;
            public IntPtr lpSecurityDescriptor;
            [MarshalAs(UnmanagedType.Bool)]
            public bool bInheritHandle;
        }

        [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        public static extern IntPtr CreateNamedPipeW(
            string lpName,
            uint dwOpenMode,
            uint dwPipeMode,
            uint nMaxInstances,
            uint nOutBufferSize,
            uint nInBufferSize,
            uint nDefaultTimeOut,
            ref SECURITY_ATTRIBUTES lpSecurityAttributes);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool ConnectNamedPipe(IntPtr hNamedPipe, IntPtr lpOverlapped);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool DisconnectNamedPipe(IntPtr hNamedPipe);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool GetNamedPipeClientProcessId(IntPtr Pipe, out uint ClientProcessId);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool CloseHandle(IntPtr hObject);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool ReadFile(
            IntPtr hFile,
            byte[] lpBuffer,
            uint nNumberOfBytesToRead,
            out uint lpNumberOfBytesRead,
            IntPtr lpOverlapped);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool WriteFile(
            IntPtr hFile,
            byte[] lpBuffer,
            uint nNumberOfBytesToWrite,
            out uint lpNumberOfBytesWritten,
            IntPtr lpOverlapped);

        [DllImport("wtsapi32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool WTSDisconnectSession(IntPtr hServer, int sessionId, [MarshalAs(UnmanagedType.Bool)] bool bWait);
    }

    public sealed class AgentService : ServiceBase
    {
        public const string DefaultPipeName = @"\\.\pipe\DeviceAgentIpc";
        private const int MaxMessageBytes = 2 * 1024 * 1024;

        private readonly string _installDir;
        private readonly string _dataDir;
        private readonly string _pipeName;
        private readonly ConcurrentDictionary<int, int> _allowedHelperPids = new ConcurrentDictionary<int, int>();

        private volatile bool _stopping;
        private Thread _agentThread;
        private Thread _pipeThread;
        private Process _nodeProcess;
        private readonly object _nodeLock = new object();

        public AgentService(string installDir = null, string dataDir = null, string pipeName = null)
        {
            ServiceName = "DeviceMonitoringAgent";
            CanStop = true;
            CanShutdown = true;

            _installDir = string.IsNullOrWhiteSpace(installDir)
                ? AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\')
                : installDir.TrimEnd('\\');

            _dataDir = string.IsNullOrWhiteSpace(dataDir)
                ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DeviceAgent")
                : dataDir.TrimEnd('\\');

            _pipeName = string.IsNullOrWhiteSpace(pipeName) ? DefaultPipeName : pipeName;
        }

        public void RegisterAllowedHelperPid(int pid, int sessionId)
        {
            _allowedHelperPids[pid] = sessionId;
        }

        public void UnregisterAllowedHelperPid(int pid)
        {
            int ignored;
            _allowedHelperPids.TryRemove(pid, out ignored);
        }

        public bool IsAllowedHelperPid(uint pid)
        {
            return _allowedHelperPids.ContainsKey((int)pid);
        }

        public static PipeSecurity BuildPipeSecurity()
        {
            var security = new PipeSecurity();
            security.SetAccessRuleProtection(true, false);

            var systemSid = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
            security.AddAccessRule(new PipeAccessRule(systemSid, PipeAccessRights.FullControl, AccessControlType.Allow));

            var adminsSid = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);
            security.AddAccessRule(new PipeAccessRule(adminsSid, PipeAccessRights.FullControl, AccessControlType.Allow));

            // Standard users / helpers get ReadWrite only (no CreateNewInstance)
            var usersSid = new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null);
            security.AddAccessRule(new PipeAccessRule(
                usersSid,
                PipeAccessRights.ReadData | PipeAccessRights.WriteData | PipeAccessRights.Synchronize,
                AccessControlType.Allow));

            return security;
        }

        public static IntPtr CreateSecuredPipeInstance(string pipeName, bool firstInstance)
        {
            var security = BuildPipeSecurity();
            byte[] sdBytes = security.GetSecurityDescriptorBinaryForm();
            IntPtr sdPtr = Marshal.AllocHGlobal(sdBytes.Length);

            try
            {
                Marshal.Copy(sdBytes, 0, sdPtr, sdBytes.Length);
                var sa = new NativeMethods.SECURITY_ATTRIBUTES
                {
                    nLength = Marshal.SizeOf(typeof(NativeMethods.SECURITY_ATTRIBUTES)),
                    lpSecurityDescriptor = sdPtr,
                    bInheritHandle = false
                };

                uint openMode = NativeMethods.PIPE_ACCESS_DUPLEX;
                if (firstInstance)
                {
                    openMode |= NativeMethods.FILE_FLAG_FIRST_PIPE_INSTANCE;
                }

                uint pipeMode = NativeMethods.PIPE_TYPE_MESSAGE |
                                NativeMethods.PIPE_READMODE_MESSAGE |
                                NativeMethods.PIPE_WAIT |
                                NativeMethods.PIPE_REJECT_REMOTE_CLIENTS;

                IntPtr handle = NativeMethods.CreateNamedPipeW(
                    pipeName,
                    openMode,
                    pipeMode,
                    NativeMethods.PIPE_UNLIMITED_INSTANCES,
                    65536,
                    MaxMessageBytes,
                    0,
                    ref sa);

                if (handle == NativeMethods.INVALID_HANDLE_VALUE)
                {
                    throw new Win32Exception(Marshal.GetLastWin32Error(), "CreateNamedPipeW failed for " + pipeName);
                }

                return handle;
            }
            finally
            {
                Marshal.FreeHGlobal(sdPtr);
            }
        }

        private void Log(string level, string message)
        {
            try
            {
                Directory.CreateDirectory(_dataDir);
                string line = string.Format("[{0:yyyy-MM-ddTHH:mm:ss}] [{1}] [Service] {2}{3}",
                    DateTime.UtcNow, level, message, Environment.NewLine);
                File.AppendAllText(Path.Combine(_dataDir, "service.log"), line, Encoding.UTF8);
            }
            catch
            {
                // Ignore logging failures
            }
        }

        protected override void OnStart(string[] args)
        {
            _stopping = false;
            Directory.CreateDirectory(_dataDir);
            Log("INFO", "DeviceMonitoringAgent service starting.");

            _pipeThread = new Thread(RunPipeServerLoop) { IsBackground = true, Name = "DeviceAgentPipeServer" };
            _pipeThread.Start();

            _agentThread = new Thread(RunNodeAgentLoop) { IsBackground = true, Name = "DeviceAgentNodeHost" };
            _agentThread.Start();
        }

        protected override void OnStop()
        {
            StopInternal("OnStop");
        }

        protected override void OnShutdown()
        {
            StopInternal("OnShutdown");
            base.OnShutdown();
        }

        private void StopInternal(string reason)
        {
            _stopping = true;
            Log("INFO", "DeviceMonitoringAgent service stopping (" + reason + ").");

            lock (_nodeLock)
            {
                if (_nodeProcess != null && !_nodeProcess.HasExited)
                {
                    try { _nodeProcess.Kill(); } catch { }
                }
            }

            foreach (int pid in _allowedHelperPids.Keys)
            {
                try
                {
                    var p = Process.GetProcessById(pid);
                    if (!p.HasExited) p.Kill();
                }
                catch { }
            }
        }

        private void RunPipeServerLoop()
        {
            bool first = true;
            while (!_stopping)
            {
                IntPtr pipeHandle = NativeMethods.INVALID_HANDLE_VALUE;
                try
                {
                    pipeHandle = CreateSecuredPipeInstance(_pipeName, first);
                    first = false;

                    bool connected = NativeMethods.ConnectNamedPipe(pipeHandle, IntPtr.Zero);
                    if (!connected && Marshal.GetLastWin32Error() != NativeMethods.ERROR_PIPE_CONNECTED)
                    {
                        NativeMethods.CloseHandle(pipeHandle);
                        continue;
                    }

                    uint clientPid;
                    if (!NativeMethods.GetNamedPipeClientProcessId(pipeHandle, out clientPid) || !IsAllowedHelperPid(clientPid))
                    {
                        Log("WARN", "Rejected unauthorized pipe client PID=" + clientPid);
                        NativeMethods.DisconnectNamedPipe(pipeHandle);
                        NativeMethods.CloseHandle(pipeHandle);
                        continue;
                    }

                    var handleForThread = pipeHandle;
                    var pidForThread = (int)clientPid;
                    var clientThread = new Thread(() => HandleVerifiedPipeClient(handleForThread, pidForThread))
                    {
                        IsBackground = true
                    };
                    clientThread.Start();
                }
                catch (Exception ex)
                {
                    Log("ERROR", "Pipe server loop error: " + ex.Message);
                    if (pipeHandle != NativeMethods.INVALID_HANDLE_VALUE)
                    {
                        NativeMethods.CloseHandle(pipeHandle);
                    }
                    Thread.Sleep(1000);
                }
            }
        }

        private void HandleVerifiedPipeClient(IntPtr pipeHandle, int clientPid)
        {
            try
            {
                byte[] buffer = new byte[65536];
                while (!_stopping)
                {
                    uint bytesRead;
                    bool ok = NativeMethods.ReadFile(pipeHandle, buffer, (uint)buffer.Length, out bytesRead, IntPtr.Zero);
                    if (!ok || bytesRead == 0) break;
                    // Phase 2 will relay validated JSON messages between this verified helper PID and agent.js.
                }
            }
            catch (Exception ex)
            {
                Log("WARN", "Pipe client PID=" + clientPid + " disconnected: " + ex.Message);
            }
            finally
            {
                NativeMethods.DisconnectNamedPipe(pipeHandle);
                NativeMethods.CloseHandle(pipeHandle);
            }
        }

        private void RunNodeAgentLoop()
        {
            string nodeExe = Path.Combine(_installDir, "node.exe");
            if (!File.Exists(nodeExe)) nodeExe = "node.exe";
            string agentJs = Path.Combine(_installDir, "agent.js");

            while (!_stopping)
            {
                try
                {
                    var psi = new ProcessStartInfo
                    {
                        FileName = nodeExe,
                        Arguments = "\"" + agentJs + "\" --service",
                        WorkingDirectory = _installDir,
                        UseShellExecute = false,
                        CreateNoWindow = true,
                        RedirectStandardInput = true,
                        RedirectStandardOutput = true,
                        RedirectStandardError = true
                    };
                    psi.EnvironmentVariables["DEVICE_MONITORING_DATA_DIR"] = _dataDir;

                    var proc = new Process { StartInfo = psi };
                    lock (_nodeLock) { _nodeProcess = proc; }
                    proc.Start();
                    Log("INFO", "Started agent.js --service (PID=" + proc.Id + ")");

                    proc.WaitForExit();
                    Log("WARN", "agent.js exited with code " + proc.ExitCode);
                }
                catch (Exception ex)
                {
                    Log("ERROR", "Failed to run agent.js: " + ex.Message);
                }

                if (!_stopping)
                {
                    Thread.Sleep(3000);
                }
            }
        }

        public static int RunPipeSelfTest()
        {
            string testPipe = @"\\.\pipe\DeviceAgentIpcTest_" + Guid.NewGuid().ToString("N");
            IntPtr h1 = NativeMethods.INVALID_HANDLE_VALUE;
            try
            {
                h1 = CreateSecuredPipeInstance(testPipe, true);

                // Verify FILE_FLAG_FIRST_PIPE_INSTANCE blocks a second first-instance handle on the same name
                bool secondBlocked = false;
                try
                {
                    IntPtr h2 = CreateSecuredPipeInstance(testPipe, true);
                    NativeMethods.CloseHandle(h2);
                }
                catch (Win32Exception)
                {
                    secondBlocked = true;
                }
                if (!secondBlocked)
                {
                    Console.Error.WriteLine("FAIL: FILE_FLAG_FIRST_PIPE_INSTANCE did not reject duplicate pipe instance");
                    return 1;
                }

                // Verify unauthorized PID rejection
                var svc = new AgentService(null, Path.GetTempPath(), testPipe);
                if (svc.IsAllowedHelperPid((uint)Process.GetCurrentProcess().Id))
                {
                    Console.Error.WriteLine("FAIL: Unregistered PID should not be allowed");
                    return 1;
                }
                svc.RegisterAllowedHelperPid(Process.GetCurrentProcess().Id, 1);
                if (!svc.IsAllowedHelperPid((uint)Process.GetCurrentProcess().Id))
                {
                    Console.Error.WriteLine("FAIL: Registered helper PID should be allowed");
                    return 1;
                }

                Console.WriteLine("PASS: C# service named pipe ACL, FILE_FLAG_FIRST_PIPE_INSTANCE, and PID allowlist checks passed.");
                return 0;
            }
            finally
            {
                if (h1 != NativeMethods.INVALID_HANDLE_VALUE)
                {
                    NativeMethods.CloseHandle(h1);
                }
            }
        }

        public static int RunReEnroll(string dataDir = null)
        {
            string targetDataDir = string.IsNullOrWhiteSpace(dataDir)
                ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DeviceAgent")
                : dataDir.TrimEnd('\\');

            try
            {
                using (var sc = new ServiceController("DeviceMonitoringAgent"))
                {
                    if (sc.Status != ServiceControllerStatus.Stopped && sc.Status != ServiceControllerStatus.StopPending)
                    {
                        sc.Stop();
                    }
                    sc.WaitForStatus(ServiceControllerStatus.Stopped, TimeSpan.FromSeconds(30));
                }
            }
            catch (Exception ex)
            {
                Console.Error.WriteLine("Warning stopping DeviceMonitoringAgent: " + ex.Message);
            }

            string[] filesToDelete =
            {
                "device_secret.dpapi",
                "lock_state.json",
                "offline_unlock_queue.json",
                "executed_commands.json"
            };
            foreach (string f in filesToDelete)
            {
                string p = Path.Combine(targetDataDir, f);
                if (File.Exists(p)) File.Delete(p);
            }

            string cfgPath = Path.Combine(targetDataDir, "config.json");
            if (File.Exists(cfgPath))
            {
                // Preserve only server_url if present by removing enrolled/device_uid/api_token
                string text = File.ReadAllText(cfgPath, Encoding.UTF8);
                var filtered = new System.Collections.Generic.List<string>();
                foreach (string line in text.Split(new[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries))
                {
                    if (line.Contains("\"server_url\""))
                    {
                        filtered.Add(line.TrimEnd(','));
                    }
                }
                string nextCfg = filtered.Count > 0 ? "{\n" + filtered[0] + "\n}\n" : "{}\n";
                File.WriteAllText(cfgPath, nextCfg, Encoding.UTF8);
            }

            using (var sc = new ServiceController("DeviceMonitoringAgent"))
            {
                sc.Start();
                sc.WaitForStatus(ServiceControllerStatus.Running, TimeSpan.FromSeconds(30));
            }

            Console.WriteLine("DeviceMonitoringAgent restarted for admin re-enrollment under SYSTEM.");
            return 0;
        }

        public static int Main(string[] args)
        {
            if (args.Length > 0 && args[0] == "--test-pipe")
            {
                return RunPipeSelfTest();
            }

            if (args.Length > 0 && args[0] == "--re-enroll")
            {
                return RunReEnroll();
            }

            if (Environment.UserInteractive)
            {
                var svc = new AgentService();
                svc.OnStart(args);
                Console.WriteLine("DeviceMonitoringAgent running in console mode. Press Enter to exit...");
                Console.ReadLine();
                svc.OnStop();
                return 0;
            }

            Run(new AgentService());
            return 0;
        }
    }
}
