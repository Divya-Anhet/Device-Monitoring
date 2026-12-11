<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DevicePlacementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'zone_id' => ['required', 'integer', 'exists:zones,id'],
            'location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')->where('zone_id', $this->integer('zone_id')),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'zone_id.required' => 'Select a zone.',
            'location_id.required' => 'Select a location.',
            'location_id.exists' => 'Select a location in the chosen zone.',
        ];
    }
}
