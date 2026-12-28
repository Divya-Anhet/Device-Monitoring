<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class StoreDeviceRequest extends DevicePlacementRequest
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
        $zones = config('zones', []);
        $zone = $this->input('zone');
        $locationsForZone = is_string($zone) && isset($zones[$zone]) ? $zones[$zone] : [];

        $placementRules = $this->hasAny(['zone_id', 'location_id']) ? parent::rules() : [
            'zone' => ['required', 'string', Rule::in(array_keys($zones))],
            'location' => ['required', 'string', Rule::in($locationsForZone)],
        ];

        return [
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('status', 'active')],
            'name' => ['required', 'string', 'max:255'],
            'asset_code' => ['required', 'string', 'max:50', Rule::unique('devices', 'asset_code')],
            'platform' => ['required', 'string', 'in:windows,android'],
            'management_mode' => ['sometimes', 'required', 'string',
                Rule::in($this->input('platform') === 'android' ? ['standard', 'fully_managed'] : ['standard'])],
            'organization_id' => [
                Rule::requiredIf($this->input('management_mode') === 'fully_managed'),
                Rule::prohibitedIf($this->input('management_mode') !== 'fully_managed'),
                'nullable', 'uuid',
            ],
        ] + $placementRules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'zone.in' => 'Choose a zone from the list.',
            'location.in' => 'Choose a location that belongs to the selected zone.',
        ] + parent::messages();
    }
}
