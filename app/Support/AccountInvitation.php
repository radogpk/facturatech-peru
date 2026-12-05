<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Accounts are created by someone else (registration is closed): the new person sets their own password
 * through a reset link, which is emailed and also returned so it can be shared by WhatsApp.
 */
final class AccountInvitation
{
    /** @param array{name: string, email: string, company_id: ?int, role: string} $attributes */
    public static function create(array $attributes): User
    {
        $user = User::create([...$attributes, 'password' => Str::password(32)]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /** Emails a fresh link (invalidating previous ones) and returns it. */
    public static function send(User $user): string
    {
        $token = Password::broker()->createToken($user);
        $user->sendPasswordResetNotification($token);

        return route('password.reset', ['token' => $token, 'email' => $user->email]);
    }
}
