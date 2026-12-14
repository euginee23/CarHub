<?php

namespace App\Actions\Fortify;

use App\Enums\EmailCodePurpose;
use App\Models\User;
use App\Support\TrustedDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * A step in Fortify's login pipeline: when the email and password are right but
 * the browser is not trusted yet, email a code and ask for it before logging in.
 * Wrong passwords carry on to Fortify, which fails and throttles them as usual.
 */
class RequireEmailCode
{
    /**
     * Session key holding who is halfway through logging in.
     */
    public const string SESSION_KEY = 'login.email_code';

    public function __construct(protected SendEmailCode $sendEmailCode) {}

    /**
     * Handle the incoming login request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('carhub.auth.email_codes')) {
            return $next($request);
        }

        $user = User::where(Fortify::username(), $request->input(Fortify::username()))->first();

        if ($user === null || ! Auth::guard()->getProvider()->validateCredentials($user, ['password' => (string) $request->input('password')])) {
            return $next($request);
        }

        if (! $user->usesEmailCodes() || TrustedDevice::isTrusted($request, $user)) {
            return $next($request);
        }

        $request->session()->put(self::SESSION_KEY, [
            'id' => $user->id,
            'remember' => $request->boolean('remember'),
            'started_at' => now()->getTimestamp(),
        ]);

        // Logging in again straight away reuses the code that was just sent.
        if (! $this->sendEmailCode->recentlySent($user, EmailCodePurpose::Login)) {
            try {
                $this->sendEmailCode->handle($user, EmailCodePurpose::Login);
            } catch (ValidationException $exception) {
                $request->session()->forget(self::SESSION_KEY);

                throw ValidationException::withMessages([Fortify::username() => $exception->errors()['code'] ?? [__('We could not send the email just now. Try again in a minute.')]]);
            }
        }

        return $this->toCodePage();
    }

    /**
     * Send the person to the page where they type the code.
     */
    protected function toCodePage(): Response
    {
        return redirect()->route('login.code');
    }
}
