<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

final class UpdatePasswordRequest extends FormRequest
{
    private const SAME_PASSWORD_MESSAGE = 'Kata sandi baru tidak boleh sama dengan kata sandi saat ini.';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => [
                'required',
                'string',
                Password::defaults(),
                'confirmed',
                'different:current_password',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.different' => self::SAME_PASSWORD_MESSAGE,
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $user = $this->user();

            if (! $user instanceof User) {
                return;
            }

            $password = $this->input('password');

            if (! is_string($password) || $password === '') {
                return;
            }

            if (! Hash::check($password, $user->password)) {
                return;
            }

            if (! in_array(self::SAME_PASSWORD_MESSAGE, $validator->errors()->get('password'), true)) {
                $validator->errors()->add('password', self::SAME_PASSWORD_MESSAGE);
            }
        });
    }
}
