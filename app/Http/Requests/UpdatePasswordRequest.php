<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;

class UpdatePasswordRequest extends FormRequest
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
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('current_password')) {
                    return;
                }

                /** @var User|null $user */
                $user = $this->user();

                if ($user === null || ! is_string($user->password) || $user->password === '') {
                    $validator->errors()->add(
                        'current_password',
                        'This account uses Google sign-in and does not have a local password.',
                    );

                    return;
                }

                if (! Hash::check((string) $this->input('current_password'), $user->password)) {
                    $validator->errors()->add(
                        'current_password',
                        'The current password is incorrect.',
                    );

                    return;
                }

                if (! $validator->errors()->has('password') && Hash::check((string) $this->input('password'), $user->password)) {
                    $validator->errors()->add(
                        'password',
                        'The new password must be different from your current password.',
                    );
                }
            },
        ];
    }
}
