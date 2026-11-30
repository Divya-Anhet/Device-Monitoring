<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssueDeviceCommandRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function rules(): array
    {
        $allowed = config('monitoring.allowed_command_types', ['lock']);

        return [
            'type' => ['required', 'string', Rule::in($allowed)],
        ];
    }
}
