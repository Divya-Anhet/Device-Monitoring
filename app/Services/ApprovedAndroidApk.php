<?php

namespace App\Services;

use App\Models\ManagedApp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
        $hash = hash_file('sha256', $apk->getPathname());
        if (! hash_equals(strtolower($expected['sha256']), $hash)) {
            throw ValidationException::withMessages(['apk' => 'APK SHA-256 does not match the approved digest.']);
        }

        $badging = $this->inspect([config('android_management.aapt'), 'dump', 'badging', $apk->getPathname()]);
        $manifest = strtok($badging, "\r\n");
        if (! preg_match("/^package: name='([A-Za-z][A-Za-z0-9_]*(?:\\.[A-Za-z][A-Za-z0-9_]*)+)' versionCode='([0-9]+)' versionName='([^'\\r\\n]*)'/", $manifest, $parts)
            || str_contains($manifest, " split='")
            || $parts[1] !== $expected['package_id'] || (int) $parts[2] !== (int) $expected['version_code']
            || self::protectedPackage($parts[1])) {
            throw ValidationException::withMessages(['apk' => 'A standalone APK for the declared package and version code is required.']);
        }

        $tool = config('android_management.apksigner');
        $signerCommand = str_ends_with($tool, '.jar') ? ['java', '-jar', $tool] : [$tool];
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
        try {
            $process = new Process($command, timeout: 20);
            $process->mustRun();

            return $process->getOutput();
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('Android APK inspection failed', [
                'inspection' => in_array('badging', $command, true) ? 'manifest' : 'signature',
                'exit_code' => isset($process) ? $process->getExitCode() : null,
            ]);
            throw ValidationException::withMessages(['apk' => in_array('badging', $command, true)
                ? 'The Android SDK could not read the APK manifest.'
                : 'The Android SDK could not verify the APK signing certificate.']);
        }
    }
}

