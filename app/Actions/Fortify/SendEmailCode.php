<?php

namespace App\Actions\Fortify;

use App\Enums\EmailCodePurpose;
use App\Models\EmailCode;
use App\Models\User;
use App\Notifications\EmailCodeNotification;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendEmailCode
{
    /**
     * Email the user a fresh six-digit code, replacing any earlier one for the same
     * purpose. A new code can be asked for once a minute.
     *
     * @throws ValidationException
     */
    public function handle(User $user, EmailCodePurpose $purpose): EmailCode
    {
        if ($this->recentlySent($user, $purpose)) {
            throw ValidationException::withMessages(['code' => __('A code was just sent. Wait a minute before asking for another one.')]);
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $minutes = (int) config('carhub.auth.code_minutes');

        $user->emailCodes()->where('purpose', $purpose)->whereNull('used_at')->update(['used_at' => now()]);

        $emailCode = $user->emailCodes()->create([
            'purpose' => $purpose,
            'code_hash' => EmailCode::hash($code),
            'expires_at' => now()->addMinutes($minutes),
        ]);

        try {
            $user->notify(new EmailCodeNotification($code, $purpose, $minutes));
        } catch (Throwable $exception) {
            report($exception);
            $emailCode->delete();

            throw ValidationException::withMessages(['code' => __('We could not send the email just now. Try again in a minute.')]);
        }

        return $emailCode;
    }

    /**
     * Whether a code that can still be used went out less than a minute ago.
     */
    public function recentlySent(User $user, EmailCodePurpose $purpose): bool
    {
        $latest = $user->emailCodes()->where('purpose', $purpose)->latest('id')->first();

        return $latest?->created_at !== null
            && $latest->isUsable()
            && $latest->created_at->diffInSeconds(now()) < (int) config('carhub.auth.resend_seconds');
    }
}
