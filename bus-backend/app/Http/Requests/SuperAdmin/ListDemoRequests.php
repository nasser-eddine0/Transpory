<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class ListDemoRequests extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100', 'regex:/\A[\pL\pM\pN\s@.+\x27-]+\z/u'],
            'status' => ['sometimes', 'string', 'in:new,contacted,qualified,won,lost'],
            'city' => ['sometimes', 'string', 'max:40', 'regex:/\A[\pL\pM\pN\s.\x27-]+\z/u'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
