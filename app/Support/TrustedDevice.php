<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Remembers, in an encrypted cookie, that someone finished an email code on this
 * browser, so they are not asked again for a while. Changing the password
 * forgets every trusted device, because the password hash is part of the token.
 */
class TrustedDevice
{
    public const string COOKIE = 'carhub_trusted_device';

    /**
     * Whether this browser finished an email code for the user recently.
     */
    public static function isTrusted(Request $request, User $user): bool
    {
        $value = $request->cookie(self::COOKIE);

        return is_string($value) && hash_equals(self::token($user), $value);
    }

    /**
     * Trust this browser for the user for the configured number of days.
     */
    public static function remember(User $user): void
    {
        Cookie::queue(self::COOKIE, self::token($user), (int) config('carhub.auth.trusted_device_days') * 24 * 60, httpOnly: true);
    }

    /**
     * The value that marks the browser as trusted for this user.
     */
    protected static function token(User $user): string
    {
        return $user->id.'|'.hash_hmac('sha256', $user->id.'|'.$user->password, (string) config('app.key'));
    }
}
