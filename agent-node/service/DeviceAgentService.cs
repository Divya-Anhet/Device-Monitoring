using System;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.ServiceProcess;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using Microsoft.Win32.SafeHandles;

namespace DeviceAgentService
{
    internal static class NativeMethods
    {
        public const uint PIPE_ACCESS_DUPLEX = 0x00000003;
        public const uint FILE_FLAG_FIRST_PIPE_INSTANCE = 0x00080000;
        public const uint FILE_FLAG_OVERLAPPED = 0x40000000;

        public const uint PIPE_TYPE_BYTE = 0x00000000;
        public const uint PIPE_READMODE_BYTE = 0x00000000;
        public const uint PIPE_WAIT = 0x00000000;
        public const uint PIPE_REJECT_REMOTE_CLIENTS = 0x00000008;
        public const uint PIPE_UNLIMITED_INSTANCES = 255;

        public const int ERROR_PIPE_CONNECTED = 535;
        public const uint CREATE_UNICODE_ENVIRONMENT = 0x00000400;
        public const uint CREATE_NO_WINDOW = 0x08000000;

        public static readonly IntPtr INVALID_HANDLE_VALUE = new IntPtr(-1);

        public enum WTS_CONNECTSTATE_CLASS
        {
            WTSActive,
            WTSConnected,
            WTSConnectQuery,
            WTSShadow,
            WTSDisconnected,
            WTSIdle,
            WTSListen,
            WTSReset,
            WTSDown,
            WTSInit
        }

        [StructLayout(LayoutKind.Sequential)]
        public struct SECURITY_ATTRIBUTES
        {
            public int nLength;
            public IntPtr lpSecurityDescriptor;
            [MarshalAs(UnmanagedType.Bool)]
            public bool bInheritHandle;
        }

        [StructLayout(LayoutKind.Sequential)]
        public struct WTS_SESSION_INFO
        {
            public int SessionId;
            public IntPtr pWinStationName;
            public WTS_CONNECTSTATE_CLASS State;
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        public struct STARTUPINFO
        {
            public int cb;
            public string lpReserved;
            public string lpDesktop;
            public string lpTitle;
            public int dwX;
            public int dwY;
            public int dwXSize;
            public int dwYSize;
            public int dwXCountChars;
            public int dwYCountChars;
            public int dwFillAttribute;
            public int dwFlags;
            public short wShowWindow;
            public short cbReserved2;
            public IntPtr lpReserved2;
            public IntPtr hStdInput;
            public IntPtr hStdOutput;
            public IntPtr hStdError;
        }

        [StructLayout(LayoutKind.Sequential)]
        public struct PROCESS_INFORMATION
        {
            public IntPtr hProcess;
            public IntPtr hThread;
            public int dwProcessId;
            public int dwThreadId;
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
        public static extern bool WTSEnumerateSessions(
            IntPtr hServer,
            int Reserved,
            int Version,
            out IntPtr ppSessionInfo,
            out int pCount);

        [DllImport("wtsapi32.dll")]
        public static extern void WTSFreeMemory(IntPtr pMemory);

        [DllImport("wtsapi32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool WTSQueryUserToken(int SessionId, out IntPtr phToken);

        [DllImport("wtsapi32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool WTSDisconnectSession(IntPtr hServer, int sessionId, [MarshalAs(UnmanagedType.Bool)] bool bWait);

        [DllImport("userenv.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool CreateEnvironmentBlock(out IntPtr lpEnvironment, IntPtr hToken, [MarshalAs(UnmanagedType.Bool)] bool bInherit);

        [DllImport("userenv.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool DestroyEnvironmentBlock(IntPtr lpEnvironment);

        [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        [return: MarshalAs(UnmanagedType.Bool)]
        public static extern bool CreateProcessAsUserW(
            IntPtr hToken,
            string lpApplicationName,
            string lpCommandLine,
            IntPtr lpProcessAttributes,
            IntPtr lpThreadAttributes,
            [MarshalAs(UnmanagedType.Bool)] bool bInheritHandles,
            uint dwCreationFlags,
            IntPtr lpEnvironment,
            string lpCurrentDirectory,
            ref STARTUPINFO lpStartupInfo,
            out PROCESS_INFORMATION lpProcessInformation);
    }

    public sealed class AgentService : ServiceBase
    {
        public const string DefaultPipeName = @"\\.\pipe\DeviceAgentIpc";
        private const string IpcOutPrefix = "@@IPC_OUT@@";
        private const int MaxMessageBytes = 2 * 1024 * 1024;
        private const int HelperHeartbeatTimeoutMs = 10000;

        private readonly string _installDir;
        private readonly string _dataDir;
        private readonly string _pipeName;

        // PID -> SessionId (only PIDs launched by this service)
        private readonly ConcurrentDictionary<int, int> _allowedHelperPids = new ConcurrentDictionary<int, int>();
        // SessionId -> Helper PID
        private readonly ConcurrentDictionary<int, int> _sessionHelperPids = new ConcurrentDictionary<int, int>();
        private sealed class HelperConnection
        {
            public readonly NamedPipeServerStream Pipe;
            public readonly BlockingCollection<byte[]> Output = new BlockingCollection<byte[]>(32);

            public HelperConnection(NamedPipeServerStream pipe)
            {
                Pipe = pipe;
            }

            public void Close()
            {
                Output.CompleteAdding();
                Pipe.Dispose();
            }
        }

        // SessionId -> Connected helper
        private readonly ConcurrentDictionary<int, HelperConnection> _sessionPipes =
            new ConcurrentDictionary<int, HelperConnection>();
        // SessionId -> Last helper heartbeat UTC ticks
        private readonly ConcurrentDictionary<int, long> _sessionHeartbeats = new ConcurrentDictionary<int, long>();

        private volatile bool _stopping;
        private volatile bool _isLocked;
        private Thread _agentThread;
        private Thread _pipeThread;
        private Thread _sessionMonitorThread;
        private Process _nodeProcess;
        private readonly object _nodeLock = new object();
        private readonly object _nodeInputLock = new object();
        private long _lastAgentPulse;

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
            _sessionHelperPids[sessionId] = pid;
            _sessionHeartbeats[sessionId] = DateTime.UtcNow.Ticks;
        }

        public void UnregisterAllowedHelperPid(int pid)
        {
            int sessionId;
            if (_allowedHelperPids.TryRemove(pid, out sessionId))
            {
                int currentPid;
                if (_sessionHelperPids.TryGetValue(sessionId, out currentPid) && currentPid == pid)
                {
                    int ignored;
                    _sessionHelperPids.TryRemove(sessionId, out ignored);
                }
            }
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
                PipeAccessRights.ReadWrite,
                AccessControlType.Allow));

            return security;
        }

        public static IntPtr CreateSecuredPipeInstance(string pipeName, bool firstInstance, bool overlapped = false)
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
                if (overlapped) openMode |= NativeMethods.FILE_FLAG_OVERLAPPED;
                if (firstInstance)
                {
                    openMode |= NativeMethods.FILE_FLAG_FIRST_PIPE_INSTANCE;
                }

                uint pipeMode = NativeMethods.PIPE_TYPE_BYTE |
                                NativeMethods.PIPE_READMODE_BYTE |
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

            _sessionMonitorThread = new Thread(RunSessionMonitorLoop) { IsBackground = true, Name = "DeviceAgentSessionMonitor" };
            _sessionMonitorThread.Start();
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

            foreach (var connection in _sessionPipes.Values) connection.Close();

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

        private static bool IsProcessAlive(int pid)
        {
            if (pid <= 0) return false;
            try
            {
                var p = Process.GetProcessById(pid);
                return !p.HasExited;
            }
            catch
            {
                return false;
            }
        }

        private List<int> GetActiveInteractiveSessions()
        {
            var active = new List<int>();
            IntPtr pSessions = IntPtr.Zero;
            int count = 0;

            if (!NativeMethods.WTSEnumerateSessions(IntPtr.Zero, 0, 1, out pSessions, out count))
            {
                return active;
            }

            try
            {
                int dataSize = Marshal.SizeOf(typeof(NativeMethods.WTS_SESSION_INFO));
                for (int i = 0; i < count; i++)
                {
                    IntPtr current = new IntPtr(pSessions.ToInt64() + (i * dataSize));
                    var info = (NativeMethods.WTS_SESSION_INFO)Marshal.PtrToStructure(current, typeof(NativeMethods.WTS_SESSION_INFO));
                    if (info.SessionId > 0 && info.State == NativeMethods.WTS_CONNECTSTATE_CLASS.WTSActive)
                    {
                        active.Add(info.SessionId);
                    }
                }
            }
            finally
            {
                if (pSessions != IntPtr.Zero)
                {
                    NativeMethods.WTSFreeMemory(pSessions);
                }
            }

            return active;
        }

        private bool LaunchHelperInSession(int sessionId)
        {
            string nodeExe = Path.Combine(_installDir, "node.exe");
            if (!File.Exists(nodeExe))
            {
                Log("ERROR", "Bundled node.exe not found at " + nodeExe);
                return false;
            }
            string helperJs = Path.Combine(_installDir, "session_helper_agent.js");
            if (!File.Exists(helperJs))
            {
                Log("ERROR", "session_helper_agent.js not found at " + helperJs);
                return false;
            }

            IntPtr userToken = IntPtr.Zero;
            IntPtr envBlock = IntPtr.Zero;
            var pi = new NativeMethods.PROCESS_INFORMATION();

            try
            {
                if (!NativeMethods.WTSQueryUserToken(sessionId, out userToken))
                {
                    Log("WARN", "WTSQueryUserToken failed for session " + sessionId + " (err=" + Marshal.GetLastWin32Error() + ")");
                    return false;
                }

                NativeMethods.CreateEnvironmentBlock(out envBlock, userToken, false);

                var si = new NativeMethods.STARTUPINFO
                {
                    cb = Marshal.SizeOf(typeof(NativeMethods.STARTUPINFO)),
                    lpDesktop = @"winsta0\default"
                };

                string cmdLine = "\"" + nodeExe + "\" \"" + helperJs + "\" --session-id " + sessionId;
                uint flags = NativeMethods.CREATE_UNICODE_ENVIRONMENT | NativeMethods.CREATE_NO_WINDOW;

                if (!NativeMethods.CreateProcessAsUserW(
                    userToken,
                    nodeExe,
                    cmdLine,
                    IntPtr.Zero,
                    IntPtr.Zero,
                    false,
                    flags,
                    envBlock,
                    _installDir,
                    ref si,
                    out pi))
                {
                    Log("ERROR", "CreateProcessAsUserW failed for session " + sessionId + " (err=" + Marshal.GetLastWin32Error() + ")");
                    return false;
                }

                RegisterAllowedHelperPid(pi.dwProcessId, sessionId);
                Log("INFO", "Launched session helper PID=" + pi.dwProcessId + " in session " + sessionId);
                return true;
            }
            finally
            {
                if (pi.hThread != IntPtr.Zero) NativeMethods.CloseHandle(pi.hThread);
                if (pi.hProcess != IntPtr.Zero) NativeMethods.CloseHandle(pi.hProcess);
                if (envBlock != IntPtr.Zero) NativeMethods.DestroyEnvironmentBlock(envBlock);
                if (userToken != IntPtr.Zero) NativeMethods.CloseHandle(userToken);
            }
        }

        private void RunSessionMonitorLoop()
        {
            while (!_stopping)
            {
                try
                {
                    var activeSessions = GetActiveInteractiveSessions();
                    long nowTicks = DateTime.UtcNow.Ticks;

                    foreach (int sessionId in activeSessions)
                    {
                        int existingPid;
                        bool hasPid = _sessionHelperPids.TryGetValue(sessionId, out existingPid);
                        bool alive = hasPid && IsProcessAlive(existingPid);

                        if (!alive)
                        {
                            if (hasPid)
                            {
                                UnregisterAllowedHelperPid(existingPid);
                                SendToNodeAgent("{\"type\":\"helper_exited\",\"session_id\":" + sessionId + ",\"pid\":" + existingPid + "}");
                                if (_isLocked)
                                {
                                    Log("WARN", "Helper died while locked in session " + sessionId + "; disconnecting session.");
                                    NativeMethods.WTSDisconnectSession(IntPtr.Zero, sessionId, false);
                                }
                            }
                            LaunchHelperInSession(sessionId);
                        }
                        else if (_isLocked)
                        {
                            long lastHbTicks;
                            if (_sessionHeartbeats.TryGetValue(sessionId, out lastHbTicks))
                            {
                                double elapsedMs = TimeSpan.FromTicks(nowTicks - lastHbTicks).TotalMilliseconds;
                                if (elapsedMs > HelperHeartbeatTimeoutMs)
                                {
                                    Log("WARN", "Helper heartbeat timed out while locked in session " + sessionId + "; disconnecting session.");
                                    NativeMethods.WTSDisconnectSession(IntPtr.Zero, sessionId, false);
                                    _sessionHeartbeats[sessionId] = nowTicks;
                                }
                            }
                        }
                    }
                }
                catch (Exception ex)
                {
                    Log("ERROR", "Session monitor error: " + ex.Message);
                }

                Thread.Sleep(2000);
            }
        }

        private void RunPipeServerLoop()
        {
            bool first = true;
            while (!_stopping)
            {
                SafePipeHandle handle = null;
                NamedPipeServerStream listener = null;
                try
                {
                    // A synchronous pipe handle serializes reads and writes.
                    // Keep both directions independently pending on this handle.
                    handle = new SafePipeHandle(CreateSecuredPipeInstance(_pipeName, first, true), true);
                    first = false;
                    listener = new NamedPipeServerStream(PipeDirection.InOut, true, false, handle);
                    handle = null;
                    listener.WaitForConnection();

                    uint clientPid;
                    if (!NativeMethods.GetNamedPipeClientProcessId(listener.SafePipeHandle.DangerousGetHandle(), out clientPid)
                        || !IsAllowedHelperPid(clientPid))
                    {
                        Log("WARN", "Rejected unauthorized pipe client PID=" + clientPid);
                        continue;
                    }

                    int sessionId;
                    if (_stopping || !_allowedHelperPids.TryGetValue((int)clientPid, out sessionId)) continue;
                    var connection = new HelperConnection(listener);
                    HelperConnection old;
                    if (_sessionPipes.TryGetValue(sessionId, out old))
                    {
                        _sessionPipes[sessionId] = connection;
                        old.Close();
                    }
                    else
                    {
                        _sessionPipes[sessionId] = connection;
                    }
                    listener = null;

                    var writer = new Thread(() => WriteToHelper(connection)) { IsBackground = true };
                    writer.Start();
                    var reader = new Thread(() => HandleVerifiedPipeClient(connection, (int)clientPid, sessionId))
                    {
                        IsBackground = true
                    };
                    reader.Start();
                }
                catch (Exception ex)
                {
                    if (!_stopping) Log("ERROR", "Pipe server loop error: " + ex.Message);
                    Thread.Sleep(1000);
                }
                finally
                {
                    if (listener != null) listener.Dispose();
                    if (handle != null) handle.Dispose();
                }
            }
        }

        private void HandleVerifiedPipeClient(HelperConnection connection, int clientPid, int sessionId)
        {
            byte[] buffer = new byte[65536];
            try
            {
                using (var line = new MemoryStream())
                {
                    while (!_stopping)
                    {
                        int end = connection.Pipe.ReadAsync(buffer, 0, buffer.Length).GetAwaiter().GetResult();
                        if (end == 0) break;
                        int offset = 0;
                        while (offset < end)
                        {
                            int newline = Array.IndexOf(buffer, (byte)'\n', offset, end - offset);
                            int count = (newline < 0 ? end : newline) - offset;
                            if (line.Length + count > MaxMessageBytes)
                            {
                                Log("WARN", "Oversized pipe message from PID=" + clientPid + "; disconnecting.");
                                return;
                            }
                            line.Write(buffer, offset, count);
                            if (newline < 0) break;
                            if (line.Length > 0)
                            {
                                string json = Encoding.UTF8.GetString(line.GetBuffer(), 0, (int)line.Length).Trim();
                                _sessionHeartbeats[sessionId] = DateTime.UtcNow.Ticks;
                                SendToNodeAgent(sessionId + "\t" + json);
                            }
                            line.SetLength(0);
                            offset = newline + 1;
                        }
                    }
                }
            }
            catch (Exception ex)
            {
                Log("WARN", "Pipe client PID=" + clientPid + " disconnected: " + ex.Message);
            }
            finally
            {
                connection.Close();
                var removed = ((ICollection<KeyValuePair<int, HelperConnection>>)_sessionPipes)
                    .Remove(new KeyValuePair<int, HelperConnection>(sessionId, connection));
                if (removed)
                {
                    SendToNodeAgent("{\"type\":\"helper_exited\",\"session_id\":" + sessionId + "}");
                }
            }
        }

        private void SendToNodeAgent(string jsonLine)
        {
            Process process;
            lock (_nodeLock) { process = _nodeProcess; }
            lock (_nodeInputLock)
            {
                try
                {
                    if (process != null && !process.HasExited)
                    {
                        // Node reads UTF-8. The framework's StandardInput writer
                        // defaults to the Windows console code page.
                        byte[] line = Encoding.UTF8.GetBytes(jsonLine + "\n");
                        Stream input = process.StandardInput.BaseStream;
                        input.Write(line, 0, line.Length);
                        input.Flush();
                    }
                }
                catch (InvalidOperationException) { }
                catch (IOException) { }
            }
        }

        private void WriteToHelper(HelperConnection connection)
        {
            try
            {
                foreach (var bytes in connection.Output.GetConsumingEnumerable())
                {
                    if (_stopping || connection.Output.IsAddingCompleted) return;
                    connection.Pipe.WriteAsync(bytes, 0, bytes.Length).GetAwaiter().GetResult();
                }
            }
            catch (IOException) { connection.Close(); }
            catch (InvalidOperationException) { connection.Close(); }
        }

        private void SendToSessionPipe(int sessionId, string jsonLine)
        {
            HelperConnection connection;
            if (!_sessionPipes.TryGetValue(sessionId, out connection)) return;
            var bytes = Encoding.UTF8.GetBytes(jsonLine + "\n");
            try
            {
                if (!connection.Output.TryAdd(bytes))
                    Log("WARN", "Session helper directive backlog reached its limit in session " + sessionId);
            }
            catch (InvalidOperationException) { }
        }

        private void HandleNodeStdoutLine(string line)
        {
            if (string.IsNullOrEmpty(line) || !line.StartsWith(IpcOutPrefix)) return;
            string json = line.Substring(IpcOutPrefix.Length).Trim();

            if (json == "{\"type\":\"agent_pulse\"}")
            {
                Interlocked.Exchange(ref _lastAgentPulse, Stopwatch.GetTimestamp());
                return;
            }

            if (json.Contains("\"type\":\"set_lock_state\""))
            {
                _isLocked = json.Contains("\"locked\":true");
                return;
            }
            if (json.Contains("\"type\":\"disconnect_session\""))
            {
                Match m = Regex.Match(json, "\"session_id\"\\s*:\\s*(\\d+)");
                if (m.Success)
                {
                    int sid = int.Parse(m.Groups[1].Value);
                    NativeMethods.WTSDisconnectSession(IntPtr.Zero, sid, false);
                }
                return;
            }

            // Route to specific session_id or broadcast to all connected session pipes
            Match targetMatch = Regex.Match(json, "\"session_id\"\\s*:\\s*(\\d+)");
            if (targetMatch.Success)
            {
                int sid = int.Parse(targetMatch.Groups[1].Value);
                SendToSessionPipe(sid, json);
            }
            else
            {
                foreach (int sid in _sessionPipes.Keys)
                {
                    SendToSessionPipe(sid, json);
                }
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
                        RedirectStandardError = true,
                        StandardOutputEncoding = Encoding.UTF8,
                        StandardErrorEncoding = Encoding.UTF8
                    };
                    psi.EnvironmentVariables["DEVICE_MONITORING_DATA_DIR"] = _dataDir;

                    using (var proc = new Process { StartInfo = psi })
                    {
                        proc.OutputDataReceived += (s, e) => { if (e.Data != null) HandleNodeStdoutLine(e.Data); };
                        // Drain stderr continuously; application diagnostics already go to agent.log.
                        proc.ErrorDataReceived += (s, e) => { };
                        Interlocked.Exchange(ref _lastAgentPulse, Stopwatch.GetTimestamp());
                        proc.Start();
                        lock (_nodeLock) { _nodeProcess = proc; }
                        try
                        {
                            proc.BeginOutputReadLine();
                            proc.BeginErrorReadLine();
                            Log("INFO", "Started agent.js --service (PID=" + proc.Id + ")");
                            while (!proc.WaitForExit(1000))
                            {
                                double silenceSeconds = (Stopwatch.GetTimestamp() -
                                    Interlocked.Read(ref _lastAgentPulse)) / (double)Stopwatch.Frequency;
                                if (_stopping || silenceSeconds >= 60)
                                {
                                    if (!_stopping) Log("WARN", "Agent local event-loop pulse expired; restarting Node child.");
                                    try { proc.Kill(); } catch (InvalidOperationException) { }
                                }
                            }
                            proc.WaitForExit();
                            Log("WARN", "agent.js exited with code " + proc.ExitCode);
                            if (proc.ExitCode == 78)
                            {
                                Log("WARN", "Administrator re-enrollment is required. The agent will resume after authorized service re-enrollment.");
                                return;
                            }
                        }
                        finally
                        {
                            lock (_nodeLock) { _nodeProcess = null; }
                        }
                    }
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
            string pipeSuffix = "DeviceAgentIpcTest_" + Guid.NewGuid().ToString("N");
            string testPipe = @"\\.\pipe\" + pipeSuffix;
            IntPtr h1 = NativeMethods.INVALID_HANDLE_VALUE;
            try
            {
                h1 = CreateSecuredPipeInstance(testPipe, true);

                // 1. Verify FILE_FLAG_FIRST_PIPE_INSTANCE blocks a second pipe server on the same name
                bool secondServerBlocked = false;
                try
                {
                    IntPtr h2 = CreateSecuredPipeInstance(testPipe, true);
                    NativeMethods.CloseHandle(h2);
                }
                catch (Win32Exception)
                {
                    secondServerBlocked = true;
                }
                if (!secondServerBlocked)
                {
                    Console.Error.WriteLine("FAIL: FILE_FLAG_FIRST_PIPE_INSTANCE did not reject duplicate pipe instance");
                    return 1;
                }

                // 2. Spawn a second unauthorized client process trying to connect to the pipe and verify it gets rejected
                var svc = new AgentService(null, Path.GetTempPath(), testPipe);
                bool rejectedUnauthorizedClient = false;
                var serverThread = new Thread(() =>
                {
                    if (NativeMethods.ConnectNamedPipe(h1, IntPtr.Zero) || Marshal.GetLastWin32Error() == NativeMethods.ERROR_PIPE_CONNECTED)
                    {
                        uint clientPid;
                        if (NativeMethods.GetNamedPipeClientProcessId(h1, out clientPid) && !svc.IsAllowedHelperPid(clientPid))
                        {
                            rejectedUnauthorizedClient = true;
                            NativeMethods.DisconnectNamedPipe(h1);
                        }
                    }
                });
                serverThread.IsBackground = true;
                serverThread.Start();

                var clientPsi = new ProcessStartInfo
                {
                    FileName = "powershell.exe",
                    Arguments = "-NoProfile -Command \"try { $p = New-Object System.IO.Pipes.NamedPipeClientStream('.', '" + pipeSuffix + "', [System.IO.Pipes.PipeDirection]::InOut); $p.Connect(2000); $p.WriteByte(65); $p.Flush(); $p.Dispose() } catch {}\"",
                    UseShellExecute = false,
                    CreateNoWindow = true
                };
                using (var rogue = Process.Start(clientPsi))
                {
                    rogue.WaitForExit(5000);
                }
                if (!serverThread.Join(1500))
                {
                    // Unblock ConnectNamedPipe if the child process could not connect
                    try
                    {
                        using (var unblocker = new NamedPipeClientStream(".", pipeSuffix, PipeDirection.InOut))
                        {
                            unblocker.Connect(500);
                        }
                    }
                    catch { }
                    serverThread.Join(1500);
                }

                if (!rejectedUnauthorizedClient)
                {
                    Console.Error.WriteLine("FAIL: Unauthorized second process was not rejected by PID check");
                    return 1;
                }

                svc.RegisterAllowedHelperPid(Process.GetCurrentProcess().Id, 1);
                if (!svc.IsAllowedHelperPid((uint)Process.GetCurrentProcess().Id))
                {
                    Console.Error.WriteLine("FAIL: Registered helper PID should be allowed");
                    return 1;
                }

                Console.WriteLine("PASS: C# service named pipe ACL, FILE_FLAG_FIRST_PIPE_INSTANCE, and unauthorized second-process rejection passed.");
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
                "secrets.dpapi",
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
                string text = File.ReadAllText(cfgPath, Encoding.UTF8);
                var filtered = new List<string>();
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
