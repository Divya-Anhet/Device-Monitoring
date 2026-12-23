<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

class DeviceEnrollmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'enrollment_token' => ['required', 'string', 'max:128'],
            'android_management' => ['sometimes', 'array:protocol,sdk_int,device_owner,device_admin_active,enrollment_id'],
            'android_management.protocol' => ['required_with:android_management', 'integer', 'in:1'],
            'android_management.sdk_int' => ['required_with:android_management', 'integer', 'min:31', 'max:1000'],
            'android_management.device_owner' => ['required_with:android_management', 'boolean'],
            'android_management.device_admin_active' => ['required_with:android_management', 'boolean'],
            'android_management.enrollment_id' => ['required_with:android_management', 'string', 'regex:/^[A-Za-z0-9_-]{8,128}$/D'],
            'support_consent_version' => ['sometimes', 'integer', 'in:'.\App\Models\DeviceSupportConsent::VERSION],
            'hardware_uuid' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'in:windows,android'],
            'os_name' => ['required', 'string', 'max:100'],
            'os_version' => ['required', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Handle a failed validation attempt for API requests.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Validation failed for device enrollment payload.',
            'errors' => $validator->errors(),
        ], Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
