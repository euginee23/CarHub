<?php

namespace App\Actions\Fortify;

use App\Enums\EmailCodePurpose;
use App\Models\EmailCode;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class CheckEmailCode
{
    /**
     * Use up the user's latest code if it matches. Each wrong guess counts; after
     * a few, or once it expires, a new code must be sent.
     *
     * @throws ValidationException
     */
    public function handle(User $user, EmailCodePurpose $purpose, string $code): void
    {
        $emailCode = $user->emailCodes()->where('purpose', $purpose)->whereNull('used_at')->latest('id')->first();
        $code = preg_replace('/\D+/', '', $code) ?? '';

        if ($emailCode === null || ! $emailCode->isUsable()) {
            throw ValidationException::withMessages(['code' => __('This code has expired. Tap “Send a new code” and use the newest email.')]);
        }

        if (! hash_equals($emailCode->code_hash, EmailCode::hash($code))) {
            $emailCode->increment('attempts');

            throw ValidationException::withMessages(['code' => $emailCode->attempts >= EmailCode::MAX_ATTEMPTS
                ? __('Too many wrong codes. Tap “Send a new code” to get another one.')
                : __('That code is not right. Check the newest email from CarHub and try again.')]);
        }

        $emailCode->forceFill(['used_at' => now()])->save();
    }
}
