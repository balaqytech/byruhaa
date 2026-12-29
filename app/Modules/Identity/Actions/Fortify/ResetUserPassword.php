<?php

namespace App\Modules\Identity\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Modules\Identity\Models\Customer;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(CanResetPassword $user, array $input): void
    {
        if ($user instanceof Customer && $user->passwordless_only) {
            throw ValidationException::withMessages(['email' => 'يرجى استخدام رابط الدخول عبر واتساب.']);
        }

        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => $input['password'],
        ])->save();
    }
}
