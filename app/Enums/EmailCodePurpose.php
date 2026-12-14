<?php

namespace App\Enums;

/**
 * What a code emailed to a user proves: that the email address is theirs, or
 * that it is really them logging in on a new device.
 */
enum EmailCodePurpose: string
{
    case Verify = 'verify';
    case Login = 'login';

    /**
     * What the code lets the user do, for the email.
     */
    public function label(): string
    {
        return match ($this) {
            self::Verify => __('verify your email address'),
            self::Login => __('log in'),
        };
    }
}
