<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                // @bots.invalid is the bot roster's (audit B-04). ascii, because
                // MySQL compares 'bóts' equal to 'bots'.
                'ascii',
                'doesnt_end_with:@bots.invalid',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // Moving the account to another address takes the password, so a
            // stolen session cannot do it (security review S-11).
            'current_password' => $this->input('email') === $this->user()->email
                ? ['exclude']
                : ['required', 'current_password'],
        ];
    }
}
