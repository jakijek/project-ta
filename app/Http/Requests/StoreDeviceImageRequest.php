<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreDeviceImageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->attributes->has('authenticated_device');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'string', 'max:100'],
            'request_id' => ['nullable', 'uuid'],
            'source' => ['required', 'in:manual,threshold,test'],
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=6000,max_height=6000'],
            'temperature_c' => ['nullable', 'numeric', 'between:-40,85'],
            'humidity_pct' => ['nullable', 'numeric', 'between:0,100'],
            'gas_adc' => ['nullable', 'integer', 'between:0,65535'],
        ];
    }
}
