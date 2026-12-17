<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreDemoRequest extends FormRequest
{
    private const ALLOWED_FIELDS = ['schoolName', 'city', 'email', 'fleetSize'];

    private const FLEET_SIZES = [
        "1 \u{00E0} 9 v\u{00E9}hicules",
        "10 \u{00E0} 25 v\u{00E9}hicules",
        "26 \u{00E0} 50 v\u{00E9}hicules",
        "Plus de 50 v\u{00E9}hicules",
    ];    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $schoolName = $this->input('schoolName');
        $city = $this->input('city');
        $email = $this->input('email');

        $this->merge([
            'schoolName' => is_string($schoolName) ? trim($schoolName) : $schoolName,
            'city' => is_string($city) ? trim($city) : $city,
            'email' => is_string($email) ? strtolower(trim($email)) : $email,
        ]);
    }

    public function rules(): array
    {
        $noControls = static fn (string $attribute, mixed $value, \Closure $fail) =>
            is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value)
                ? $fail('The '.$attribute.' field contains invalid characters.')
                : null;

        return [
            'schoolName' => ['required', 'string', 'max:160', $noControls],
            'city' => ['required', 'string', 'max:40', 'regex:/\A[\pL\pM\pN .\x27-]+\z/u', $noControls],
            'email' => ['required', 'string', 'email:rfc', 'max:254', $noControls],
            'fleetSize' => ['required', 'string', 'in:'.implode(',', self::FLEET_SIZES), $noControls],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unexpected = array_diff(array_keys($this->all()), self::ALLOWED_FIELDS);

            if ($unexpected !== []) {
                $validator->errors()->add('request', 'The request contains unsupported fields.');
            }
        });
    }
}
