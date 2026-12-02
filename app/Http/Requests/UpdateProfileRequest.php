<?php

namespace App\Http\Requests;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProfileRequest extends FormRequest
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
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($this->user()?->user_id, 'user_id'),
            ],
            'nik' => ['sometimes', 'digits:16'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25', 'regex:/^(?:\+62|62|0)8[1-9][0-9]{7,11}$/'],
            'gender' => ['sometimes', 'string', Rule::in(['MALE', 'FEMALE'])],
            'date_of_birth' => ['sometimes', 'date', 'after:1900-01-01', 'before:today'],
            'openmrs_consent' => [
                'sometimes',
                'boolean',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_bool($value)) {
                        $fail('The '.$attribute.' field must be true or false.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'The phone number must be a valid Indonesian mobile number (e.g. 081234567890 or +6281234567890).',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->filled('nik') || $validator->errors()->has('nik')) {
                    return;
                }

                $nikHash = User::hashNik((string) $this->input('nik'));
                $exists = User::query()
                    ->where('nik_hash', $nikHash)
                    ->whereKeyNot($this->user()?->user_id)
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('nik', 'The NIK has already been registered.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $attributes = [];

        if ($this->has('email')) {
            $attributes['email'] = Str::lower((string) $this->input('email'));
        }

        if ($this->has('nik')) {
            $attributes['nik'] = trim((string) $this->input('nik'));
        }

        if (is_string($this->input('phone'))) {
            $normalizedPhone = preg_replace('/[\s\-.]+/', '', trim((string) $this->input('phone')));
            $attributes['phone'] = $normalizedPhone === '' ? null : $normalizedPhone;
        }

        if ($this->has('gender')) {
            $attributes['gender'] = Str::upper(trim((string) $this->input('gender')));
        }

        if ($attributes !== []) {
            $this->merge($attributes);
        }
    }
}
