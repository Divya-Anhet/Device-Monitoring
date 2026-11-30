<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceActivitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'activities' => ['required', 'array', 'min:1', 'max:200'],
            'activities.*.client_event_id' => ['required', 'string', 'max:255'],
            'activities.*.type' => [
                'required',
                'string',
                Rule::in(['login', 'logout', 'lock', 'unlock', 'app_focus', 'idle_start', 'idle_end']),
            ],
            'activities.*.windows_username' => ['nullable', 'string', 'max:255'],
            'activities.*.app_name' => ['nullable', 'string', 'max:255'],
            'activities.*.process_name' => ['nullable', 'string', 'max:255'],
            'activities.*.window_title' => ['nullable', 'string', 'max:500'],
            'activities.*.started_at' => ['required', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s\Z,Y-m-d H:i:s,c'],
            'activities.*.ended_at' => [
                'nullable',
                'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s\Z,Y-m-d H:i:s,c',
                'after_or_equal:activities.*.started_at',
            ],
            'activities.*.duration_seconds' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
