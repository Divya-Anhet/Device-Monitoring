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
        $allowed = config('monitoring.allowed_command_types', ['lock', 'unlock', 'restart', 'update_server_url']);
        $allowedDomains = config('monitoring.allowed_server_domains', ['deicemonitoring.duckdns.org']);

        return [
            'type' => ['required', 'string', Rule::in($allowed)],
            'confirm_device_name' => ['required_if:type,wipe', 'nullable', 'string'],
            'password' => ['required_if:type,wipe', 'nullable', 'string', 'current_password'],
            'managed_app_id' => ['required_if:type,install_app,uninstall_app', 'nullable', 'integer', 'exists:managed_apps,id'],
            'server_url' => [
                'required_if:type,update_server_url',
                'nullable',
                'url',
                function (string $attribute, mixed $value, \Closure $fail) use ($allowedDomains) {
                    if ($this->input('type') !== 'update_server_url' || ! is_string($value)) {
                        return;
                    }
                    $parts = parse_url($value);
                    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                    $host = strtolower((string) ($parts['host'] ?? ''));
                    if ($scheme !== 'https') {
                        $fail('The server URL must use HTTPS.');

                        return;
                    }
                    if (! in_array($host, array_map('strtolower', $allowedDomains), true)) {
                        $fail('The server URL domain is not in the allow-listed domains.');
                    }
                },
            ],
        ];
    }
}
