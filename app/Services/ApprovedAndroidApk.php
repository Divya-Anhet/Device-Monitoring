<?php

namespace App\Services;

use App\Models\ManagedApp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class ApprovedAndroidApk
{
    public static function protectedPackage(string $package): bool
    {
        return ManagedApp::isProtectedAgentPackage($package)
            || preg_match('/^(android(?:\.|$)|com\.(?:android|google\.android)\.)/i', $package)
            || $package === 'com.carriez.flutter_hbb';
    }

    public function ingest(string $organization, UploadedFile $apk, array $expected, int $author): ManagedApp
    {
        if (! is_readable($apk->getPathname())) {
            $this->sdkUnavailable('manifest', 'upload_not_readable');
        }
        $hash = hash_file('sha256', $apk->getPathname());
        if (! hash_equals(strtolower($expected['sha256']), $hash)) {
            throw ValidationException::withMessages(['apk' => 'APK SHA-256 does not match the approved digest.']);
        }

        $badging = $this->inspect([config('android_management.aapt'), 'dump', 'badging', $apk->getPathname()]);
        preg_match_all('/^package: [^\r\n]+/m', $badging, $packageLines);
        $manifest = count($packageLines[0]) === 1 ? $packageLines[0][0] : '';
        if (! preg_match("/^package: name='([A-Za-z][A-Za-z0-9_]*(?:\\.[A-Za-z][A-Za-z0-9_]*)+)' versionCode='([0-9]+)' versionName='([^'\\r\\n]*)'/", $manifest, $parts)
            || str_contains($manifest, " split='")
            || $parts[1] !== $expected['package_id'] || (int) $parts[2] !== (int) $expected['version_code']
            || self::protectedPackage($parts[1])) {
            throw ValidationException::withMessages(['apk' => 'A standalone APK for the declared package and version code is required.']);
        }

        $tool = (string) config('android_management.apksigner');
        $signerCommand = str_ends_with(strtolower($tool), '.jar')
            ? [config('android_management.apksigner_java'), '-jar', $tool]
            : [$tool];
        $signed = $this->inspect([...$signerCommand, 'verify', '--min-sdk-version', '31', '--print-certs', $apk->getPathname()]);
        preg_match_all('/^Signer #\d+ certificate SHA-256 digest: ([a-f0-9]{64})\s*$/im', $signed, $matches);
        $allow = config('android_management.trusted_signers.'.$organization, []);
        $signer = strtolower($matches[1][0] ?? '');
        if (count($matches[1]) !== 1 || ! is_array($allow) || ! in_array($signer, array_map('strtolower', $allow), true)) {
            throw ValidationException::withMessages(['apk' => 'APK signer is not approved for this organization.']);
        }
        if (ManagedApp::where('organization_id', $organization)->where('package_id', $parts[1])
            ->where('version_code', (int) $parts[2])->exists()) {
            throw ValidationException::withMessages(['apk' => 'This application version is already registered.']);
        }

        $path = Storage::disk('local')->putFile('managed-android-apks/'.$organization, $apk);
        abort_unless($path, 503, 'APK storage is unavailable.');
        try {
            return ManagedApp::create([
                'organization_id' => $organization, 'platform' => 'android', 'name' => $expected['name'],
                'package_id' => $parts[1], 'version_code' => (int) $parts[2],
                'version' => substr($parts[3] ?: $parts[2], 0, 60),
                'sha256' => $hash, 'signer_sha256' => $signer, 'apk_path' => $path,
                'download_url' => '/api/v1/devices/android-apps', 'created_by' => $author,
            ]);
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
    }

    protected function inspect(array $command): string
    {
        $inspection = in_array('badging', $command, true) ? 'manifest' : 'signature';
        if (! function_exists('proc_open')) {
            $this->sdkUnavailable($inspection, 'proc_open_unavailable');
        }

        $tool = $this->findTool($command[0]);
        if ($tool === null) {
            $this->sdkUnavailable($inspection, 'tool_not_found');
        }
        $command[0] = $tool;

        if (PHP_OS_FAMILY === 'Windows' && $inspection === 'signature'
            && in_array(strtolower(pathinfo($tool, PATHINFO_EXTENSION)), ['bat', 'cmd'], true)) {
            $java = $this->findTool(config('android_management.apksigner_java'));
            if ($java === null) {
                $this->sdkUnavailable($inspection, 'java_not_found');
            }
            // Use the SDK's jar directly to keep uploaded filenames out of cmd.exe.
            $command = [$java, '-jar', dirname($tool).DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.'apksigner.jar', ...array_slice($command, 1)];
        }

        if (($command[1] ?? null) === '-jar') {
            $jar = realpath($command[2]);
            if ($jar === false || ! is_file($jar) || ! is_readable($jar)) {
                $this->sdkUnavailable($inspection, 'jar_not_readable');
            }
            $command[2] = $jar;
        }
        if (! is_executable($command[0])) {
            $this->sdkUnavailable($inspection, 'tool_not_executable');
        }

        try {
            $process = new Process($command, timeout: 20);
            $exit = $process->run();
        } catch (ProcessTimedOutException) {
            $this->sdkUnavailable($inspection, 'process_timeout');
        } catch (\RuntimeException) {
            $this->sdkUnavailable($inspection, 'process_start_failed');
        }

        if (in_array($exit, [126, 127], true) || preg_match('/error while loading shared libraries|unable to access jarfile|java_home is not set|unsupportedclassversionerror/i', $process->getErrorOutput())) {
            $this->sdkUnavailable($inspection, 'tool_runtime_failed', $exit);
        }
        if ($exit !== 0) {
            Log::warning('Android APK inspection rejected the file', ['inspection' => $inspection, 'exit_code' => $exit]);
            throw ValidationException::withMessages(['apk' => $inspection === 'manifest'
                ? 'The Android SDK could not read the APK manifest.'
                : 'The Android SDK could not verify the APK signing certificate.']);
        }

        return $process->getOutput();
    }

    private function findTool(?string $tool): ?string
    {
        if ($tool === null || $tool === '') {
            return null;
        }

        $path = strpbrk($tool, '/\\') === false ? (new ExecutableFinder)->find($tool) : realpath($tool);

        return $path && is_file($path) ? $path : null;
    }

    private function sdkUnavailable(string $inspection, string $reason, ?int $exit = null): never
    {
        Log::warning('Android APK inspection unavailable', [
            'inspection' => $inspection, 'reason' => $reason, 'exit_code' => $exit,
        ]);
        $setting = $inspection === 'manifest' ? 'ANDROID_AAPT' : 'ANDROID_APKSIGNER and ANDROID_APKSIGNER_JAVA';
        abort(503, "Android SDK inspection is unavailable. Ask the server administrator to check {$setting}.");
    }
}

