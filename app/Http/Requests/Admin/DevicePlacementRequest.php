<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DevicePlacementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'zone_id' => ['required_with:location_id', 'nullable', 'integer', 'exists:zones,id'],
            'location_id' => [
                'nullable',
                'integer',
                Rule::exists('locations', 'id')->where('zone_id', $this->integer('zone_id')),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'zone_id.required_with' => 'Select a zone for the chosen location.',
            'location_id.exists' => 'Select a location in the chosen zone.',
        ];
    }
}
