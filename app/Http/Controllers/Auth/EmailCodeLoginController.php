<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CheckEmailCode;
use App\Actions\Fortify\RequireEmailCode;
use App\Actions\Fortify\SendEmailCode;
use App\Enums\EmailCodePurpose;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TrustedDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class EmailCodeLoginController extends Controller
{
    /**
     * How long someone has to finish logging in after the password step.
     */
    protected const int MINUTES_TO_FINISH = 15;

    /**
     * Ask for the code emailed after the password was accepted.
     */
    public function show(Request $request): View|RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('login');
        }

        return view('pages::auth.login-code', ['email' => $user->email]);
    }

    /**
     * Check the code, then log the person in and trust this browser.
     */
    public function store(Request $request, CheckEmailCode $checkEmailCode): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => __('Enter the 6-digit code from the email.')]);

        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => __('That took too long. Log in again to get a new code.')]);
        }

        $checkEmailCode->handle($user, EmailCodePurpose::Login, (string) $request->input('code'));

        $remember = (bool) ($request->session()->get(RequireEmailCode::SESSION_KEY.'.remember') ?? false);
        $request->session()->forget(RequireEmailCode::SESSION_KEY);

        Auth::login($user, $remember);
        $request->session()->regenerate();

        // Typing a code sent to the address proves the address is theirs.
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        TrustedDevice::remember($user);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Email a new code.
     */
    public function resend(Request $request, SendEmailCode $sendEmailCode): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('login');
        }

        $sendEmailCode->handle($user, EmailCodePurpose::Login);

        return back()->with('status', __('A new code is on its way to :email.', ['email' => $user->email]));
    }

    /**
     * Who passed the password step on this browser, if it was recent enough.
     */
    protected function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(RequireEmailCode::SESSION_KEY);

        if (! is_array($pending) || now()->getTimestamp() - (int) ($pending['started_at'] ?? 0) > self::MINUTES_TO_FINISH * 60) {
            return null;
        }

        $userId = $pending['id'] ?? null;

        return is_int($userId) ? User::find($userId) : null;
    }
}
