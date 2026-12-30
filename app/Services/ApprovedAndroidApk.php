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

    public function analyze(string $organization, UploadedFile $apk, ?string $expectedHash = null): array
    {
        $path = $apk->getPathname();
        $hash = is_readable($path) ? hash_file('sha256', $path) : false;
        if ($hash === false) {
            $this->sdkUnavailable('manifest', 'upload_not_readable');
        }
        if ($expectedHash !== null && ! hash_equals(strtolower($expectedHash), $hash)) {
            throw ValidationException::withMessages(['apk' => 'The APK differs from the reviewed file or approved SHA-256. Analyze the selected file again.']);
        }

        $this->validateArchive($path);
        $badging = $this->inspect([config('android_management.aapt'), 'dump', 'badging', $path]);
        preg_match_all('/^package: [^\r\n]+/m', $badging, $packageLines);
        $manifest = count($packageLines[0]) === 1 ? $packageLines[0][0] : '';
        if (! preg_match("/^package: name='([A-Za-z][A-Za-z0-9_]*(?:\\.[A-Za-z][A-Za-z0-9_]*)+)' versionCode='([0-9]+)' versionName='([^'\\r\\n]*)'/", $manifest, $parts)
            || strlen($parts[1]) > 191 || (int) $parts[2] < 1 || (int) $parts[2] > 2147483647
            || str_contains($manifest, " split='")
            || preg_match('/^uses-split:/m', $badging)) {
            throw ValidationException::withMessages(['apk' => 'A standalone APK with a supported package and version code is required.']);
        }

        if (self::protectedPackage($parts[1])) {
            throw ValidationException::withMessages(['apk' => 'This package is protected and cannot be uploaded to the enterprise app catalog. Device Agent updates use the authorized upgrade process.']);
        }

        // Badging resolves the default resource label, including a coded manifest resource reference.
        preg_match("/^application-label:'([^\r\n]*)'\r?$/m", $badging, $label);
        $name = trim($label[1] ?? '');
        preg_match("/^sdkVersion:'([0-9]+)'\r?$/m", $badging, $minSdk);
        preg_match("/^targetSdkVersion:'([0-9]+)'\r?$/m", $badging, $targetSdk);

        $tool = (string) config('android_management.apksigner');
        $signerCommand = str_ends_with(strtolower($tool), '.jar')
            ? [config('android_management.apksigner_java'), '-jar', $tool]
            : [$tool];
        $signed = $this->inspect([...$signerCommand, 'verify', '--min-sdk-version', (string) max(31, (int) ($minSdk[1] ?? 31)),
            '--verbose', '--print-certs', $path]);
        preg_match_all('/^Signer #\d+ certificate SHA-256 digest: ([a-f0-9]{64})\s*$/im', $signed, $matches);
        $signers = array_map('strtolower', $matches[1]);

        // The catalog and device enforcement support one exact current signer. Never inherit approval
        // from a historical signer or accept an APK with SDK-dependent v3.1 signing identities.
        $status = 'unsupported';
        if (count($signers) === 1 && ! preg_match('/^Verified using v3\.1 .*: true\s*$/mi', $signed)) {
            $status = AndroidSignerTrust::status($organization, $signers[0]);
        }

        return [
            'name' => mb_substr($name ?: $parts[1], 0, 120), 'name_is_fallback' => $name === '',
            'package_id' => $parts[1], 'version_code' => (int) $parts[2], 'version_name' => $parts[3] ?: null,
            'size_bytes' => $apk->getSize(), 'sha256' => $hash, 'signers' => $signers, 'signer_status' => $status,
            'min_sdk' => isset($minSdk[1]) ? (int) $minSdk[1] : null, 'target_sdk' => isset($targetSdk[1]) ? (int) $targetSdk[1] : null,
        ];
    }

    protected function validateArchive(string $path): void
    {
        abort_unless(class_exists(\ZipArchive::class), 503, 'APK archive inspection is unavailable. Ask the server administrator to enable PHP ZIP.');
        $zip = new \ZipArchive;
        $invalid = fn () => ValidationException::withMessages(['apk' => 'The APK archive is malformed or exceeds safe inspection limits.']);
        if ($zip->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            throw $invalid();
        }
        try {
            $names = [];
            $totalBytes = 0;
            if ($zip->numFiles > 20000) {
                throw $invalid();
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = $entry['name'] ?? '';
                $totalBytes += $entry['size'] ?? 0;
                if ($name === '' || $name[0] === '/' || strpbrk($name, "\\:\0") !== false
                    || preg_match('~(?:^|/)\.\.?(?:/|$)~', $name) || isset($names[$name])
                    || ! empty($entry['encryption_method']) || $totalBytes > 512 * 1024 * 1024
                    || (in_array($name, ['resources.arsc', 'AndroidManifest.xml'], true) && $entry['size'] > 32 * 1024 * 1024)) {
                    throw $invalid();
                }
                $names[$name] = true;
            }
            if (! isset($names['AndroidManifest.xml'])) {
                throw $invalid();
            }
        } finally {
            $zip->close();
        }
    }

    public function ingest(string $organization, UploadedFile $apk, array $expected, int $author): ManagedApp
    {
        $metadata = $this->analyze($organization, $apk, $expected['sha256']);
        if ((isset($expected['package_id']) && $metadata['package_id'] !== $expected['package_id'])
            || (isset($expected['version_code']) && $metadata['version_code'] !== (int) $expected['version_code'])) {
            throw ValidationException::withMessages(['apk' => 'The APK package or version code differs from the declared value.']);
        }
        return \Illuminate\Support\Facades\DB::transaction(function () use ($organization, $apk, $expected, $author, $metadata) {
            app(AndroidPolicySync::class)->lockOrganization($organization, writeFirst: true);
            $signer = $metadata['signers'][0] ?? null;
            if ($metadata['signer_status'] === 'unsupported') {
                throw ValidationException::withMessages(['apk' => 'This APK signing configuration is unsupported. A single current signer is required.']);
            }
            $status = AndroidSignerTrust::status($organization, $signer);
            if ($status !== 'approved') {
                throw ValidationException::withMessages(['apk' => $status === 'revoked'
                    ? 'This APK signer has been revoked for this organization.'
                    : 'APK signer is not approved for this organization.']);
            }
            if (ManagedApp::where('organization_id', $organization)->where('package_id', $metadata['package_id'])
                ->where('version_code', $metadata['version_code'])->exists()) {
                throw ValidationException::withMessages(['apk' => 'This application version is already registered.']);
            }

            $disk = Storage::disk('local');
            $directory = 'managed-android-apks/'.$organization;
            $name = $apk->hashName();
            $path = $directory.'/'.$name;
            $this->requireStorageCapacity($disk->path($directory), $metadata['size_bytes']);
            try {
                abort_unless($disk->putFileAs($directory, $apk, $name), 503, 'APK storage is unavailable.');
                return ManagedApp::create([
                    'organization_id' => $organization, 'platform' => 'android', 'name' => $expected['name'] ?? $metadata['name'],
                    'package_id' => $metadata['package_id'], 'version_code' => $metadata['version_code'],
                    'version' => mb_substr($metadata['version_name'] ?? (string) $metadata['version_code'], 0, 60),
                    'sha256' => $metadata['sha256'], 'signer_sha256' => $signer, 'apk_path' => $path,
                    'download_url' => '/api/v1/devices/android-apps', 'created_by' => $author,
                ]);
            } catch (\Throwable $error) {
                $disk->delete($path);
                throw $error;
            }
        });
    }

    private function requireStorageCapacity(string $directory, int $size): void
    {
        while (! is_dir($directory) && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }
        $available = @disk_free_space($directory);
        $reserve = max(1, (int) config('android_management.apk_storage_reserve_mib')) * AndroidApkUploadLimits::MIB;
        abort_if($available === false || $available < $size + $reserve, 507,
            'Private APK storage has insufficient confirmed free space. Contact the server administrator.');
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
            throw ValidationException::withMessages([$inspection === 'manifest' ? 'apk' : 'signature' => $inspection === 'manifest'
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

