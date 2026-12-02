<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreAdminUserRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'role' => ['sometimes', 'string', Rule::in(['USER', 'ADMIN'])],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25'],
            'nik' => [
                'sometimes',
                'nullable',
                'digits:16',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    if (User::query()->where('nik_hash', User::hashNik($value))->exists()) {
                        $fail('The NIK has already been registered.');
                    }
                },
            ],
            'gender' => ['sometimes', 'nullable', 'string', Rule::in(['MALE', 'FEMALE'])],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'after:1900-01-01', 'before:today'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $attributes = [];

        if (is_string($this->input('email'))) {
            $attributes['email'] = Str::lower(trim($this->input('email')));
        }

        if (is_string($this->input('role'))) {
            $attributes['role'] = Str::upper(trim($this->input('role')));
        }

        if (is_string($this->input('gender'))) {
            $attributes['gender'] = Str::upper(trim($this->input('gender')));
        }

        if (is_string($this->input('nik'))) {
            $attributes['nik'] = trim($this->input('nik'));
        }

        if ($attributes !== []) {
            $this->merge($attributes);
        }
    }
}
