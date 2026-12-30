<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class AndroidApkUploadLimits
{
    public const MIB = 1048576;

    private const MULTIPART_HEADROOM = 65536;

    public static function maxFileBytes(): int
    {
        if (! filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOL)) {
            return 0;
        }

        $maximum = min(512, max(1, (int) config('android_management.apk_max_upload_mib'))) * self::MIB;
        $phpFileLimit = ini_parse_quantity(ini_get('upload_max_filesize') ?: '0');
        if ($phpFileLimit > 0) {
            $maximum = min($maximum, $phpFileLimit);
        }

        $requestLimits = [
            ini_parse_quantity(ini_get('post_max_size') ?: '0'),
            min(1024, max(0, (int) config('android_management.apk_proxy_body_max_mib'))) * self::MIB,
        ];
        foreach ($requestLimits as $limit) {
            if ($limit > 0) {
                $maximum = min($maximum, max(0, $limit - self::MULTIPART_HEADROOM));
            }
        }

        return $maximum;
    }

    public static function describeBytes(int $bytes): string
    {
        return number_format($bytes / self::MIB, 2).' MiB ('.number_format($bytes).' bytes)';
    }

    public static function validateFile(Request $request): UploadedFile
    {
        $file = $request->file('apk');
        if ($file instanceof UploadedFile) {
            $stage = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE => 'php_upload_max_filesize',
                UPLOAD_ERR_FORM_SIZE => 'multipart_form_limit',
                default => null,
            };
            if ($stage !== null) {
                self::rejectFile($request, $stage);
            }
        }

        $request->validate(['apk' => ['required', 'file']]);
        $size = $file->getSize();
        if ($size > self::maxFileBytes()) {
            self::rejectFile($request, 'application_file_limit', $size);
        }

        return $file;
    }

    public static function rejection(string $stage, ?int $size = null): JsonResponse
    {
        $maximum = self::maxFileBytes();
        $message = match ($stage) {
            'php_post_max_size' => 'PHP rejected the complete multipart request at its post_max_size limit.',
            'php_upload_max_filesize' => 'PHP rejected the file at its upload_max_filesize limit.',
            'multipart_form_limit' => 'PHP rejected the file at the multipart form limit.',
            default => 'The selected APK exceeds the application file limit.',
        };
        if ($size !== null) {
            $message .= ' Selected APK is '.self::describeBytes($size).'.';
        }
        $message .= ' Maximum APK size is '.self::describeBytes($maximum).'.';

        return response()->json([
            'message' => $message,
            'error_code' => 'android_apk_upload_too_large',
            'limit_stage' => $stage,
            'selected_bytes' => $size,
            'max_bytes' => $maximum,
        ], 413)->header('Cache-Control', 'no-store');
    }

    private static function rejectFile(Request $request, string $stage, ?int $size = null): never
    {
        $response = self::rejection($stage, $size);
        if (! $request->expectsJson()) {
            throw ValidationException::withMessages(['apk' => $response->getData()->message]);
        }

        throw new HttpResponseException($response);
    }
}
