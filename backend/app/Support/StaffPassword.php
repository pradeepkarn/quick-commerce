<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * Passwords for admin staff stay strong: a staff account can see and change everything. Customers and sellers use
 * Password::defaults() (set in AppServiceProvider), which is shorter on the owner's choice.
 */
final class StaffPassword
{
    public static function rule(): Password
    {
        return app()->isProduction()
            ? Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised()
            : Password::min(8);
    }
}
