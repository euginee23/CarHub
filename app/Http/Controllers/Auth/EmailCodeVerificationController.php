<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CheckEmailCode;
use App\Actions\Fortify\SendEmailCode;
use App\Enums\EmailCodePurpose;
use App\Http\Controllers\Controller;
use App\Support\TrustedDevice;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailCodeVerificationController extends Controller
{
    /**
     * Confirm the signed-in user's email address with the code sent to it.
     */
    public function store(Request $request, CheckEmailCode $checkEmailCode): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => __('Enter the 6-digit code from the email.')]);

        $checkEmailCode->handle($user, EmailCodePurpose::Verify, (string) $request->input('code'));

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        TrustedDevice::remember($user);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Email the signed-in user a new code.
     */
    public function resend(Request $request, SendEmailCode $sendEmailCode): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $sendEmailCode->handle($user, EmailCodePurpose::Verify);

        return back()->with('status', 'verification-code-sent');
    }
}
