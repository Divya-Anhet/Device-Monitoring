<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

class SyncApplicationsRequest extends FormRequest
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
            'inventory_refresh_id' => ['sometimes', 'uuid'],
            'applications' => ['required', 'array'],
            'applications.*.name' => ['required', 'string', 'max:255'],
            'applications.*.package_id' => ['nullable', 'string', 'max:191'],
            'applications.*.version_code' => ['nullable', 'integer', 'min:0'],
            'applications.*.kiosk_identity' => ['nullable', 'array:signer,system,eligible'],
            'applications.*.kiosk_identity.signer' => ['nullable', 'regex:/\A[0-9a-f]{64}\z/D'],
            'applications.*.kiosk_identity.system' => ['boolean'],
            'applications.*.kiosk_identity.eligible' => ['boolean'],
            'applications.*.version' => ['nullable', 'string', 'max:100'],
            'applications.*.publisher' => ['nullable', 'string', 'max:255'],
            'applications.*.installed_at' => ['nullable', 'date'],
            'applications.*.size' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Handle a failed validation attempt for API requests.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Validation failed for application synchronization payload.',
            'errors' => $validator->errors(),
        ], Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
