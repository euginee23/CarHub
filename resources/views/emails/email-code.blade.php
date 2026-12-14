{{--
    The six-digit code email, laid out like BeCISS's verification email: the
    digits in large boxes, how long they work, and a safety note.
    Variables: $code, $name, $title, $intro, $minutes.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta http-equiv="X-UA-Compatible" content="ie=edge" />
    <title>{{ $title }} — {{ config('app.name') }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f4f4f5; color: #18181b; -webkit-font-smoothing: antialiased; }
        .wrapper { max-width: 560px; margin: 40px auto; padding: 0 16px 40px; }
        .card { background: #ffffff; border-radius: 20px; overflow: hidden; box-shadow: 0 4px 24px rgba(0,0,0,0.08); }
        .header { background: linear-gradient(135deg, #2442f5 0%, #1c32d8 100%); padding: 40px 40px 32px; text-align: center; }
        .logo-text { display: inline-block; font-size: 22px; font-weight: 800; color: #ffffff; letter-spacing: -0.5px; margin-bottom: 24px; }
        .header-title { font-size: 26px; font-weight: 800; color: #ffffff; line-height: 1.2; margin-bottom: 8px; }
        .header-sub { font-size: 14px; color: rgba(255,255,255,0.85); }
        .body { padding: 36px 40px; }
        .greeting { font-size: 16px; color: #3f3f46; margin-bottom: 16px; }
        .message { font-size: 15px; color: #52525b; line-height: 1.7; margin-bottom: 32px; }
        .otp-label { font-size: 11px; font-weight: 700; letter-spacing: 1.2px; text-transform: uppercase; color: #a1a1aa; text-align: center; margin-bottom: 14px; }
        .otp-wrapper { text-align: center; margin-bottom: 12px; }
        .otp-digit { display: inline-block; width: 56px; height: 64px; margin: 0 3px; background: linear-gradient(145deg, #eff4ff, #dbe6ff); border: 2px solid #bfd3ff; border-radius: 14px; font-size: 32px; font-weight: 800; color: #2442f5; text-align: center; line-height: 60px; letter-spacing: -1px; }
        .expiry-note { text-align: center; font-size: 13px; color: #a1a1aa; margin-bottom: 32px; }
        .expiry-note strong { color: #ef4444; }
        .divider { height: 1px; background: #f4f4f5; margin: 0 0 28px; }
        .security { background: #f9fafb; border-radius: 12px; padding: 16px 20px; font-size: 13px; color: #71717a; line-height: 1.6; border: 1px solid #e4e4e7; }
        .security strong { color: #3f3f46; }
        .footer { padding: 24px 40px; background: #fafafa; border-top: 1px solid #f4f4f5; text-align: center; }
        .footer-brand { font-size: 13px; font-weight: 700; color: #2442f5; letter-spacing: 0.5px; margin-bottom: 6px; }
        .footer-text { font-size: 12px; color: #a1a1aa; line-height: 1.6; }
        @media only screen and (max-width: 480px) {
            .wrapper { margin: 0 auto; padding: 0 8px 24px; }
            .card { border-radius: 16px; }
            .header { padding: 28px 20px 24px; }
            .header-title { font-size: 22px; }
            .body { padding: 24px 20px; }
            .message { font-size: 14px; margin-bottom: 24px; }
            .otp-digit { width: 42px; height: 50px; margin: 0 2px; font-size: 24px; line-height: 46px; border-radius: 10px; }
            .footer { padding: 20px; }
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="card">
            <div class="header">
                <span class="logo-text">{{ config('app.name') }}</span>
                <div class="header-title">{{ $title }}</div>
                <div class="header-sub">{{ __('Vehicle rentals from verified companies') }}</div>
            </div>

            <div class="body">
                <p class="greeting">{{ __('Hi,') }} <strong>{{ $name }}</strong>!</p>
                <p class="message">{{ $intro }}</p>

                <div class="otp-label">{{ __('Your code') }}</div>

                <div class="otp-wrapper" data-test="email-code-digits">
                    @foreach (str_split($code) as $digit)
                        <span class="otp-digit">{{ $digit }}</span>
                    @endforeach
                </div>

                <p class="expiry-note">
                    {!! __('This code expires in :minutes.', ['minutes' => '<strong>'.e(trans_choice('{1} :count minute|[2,*] :count minutes', $minutes, ['count' => $minutes])).'</strong>']) !!}
                </p>

                <div class="divider"></div>

                <div class="security">
                    <strong>{{ __('Never share this code.') }}</strong>
                    {{ __('CarHub staff and rental companies will never ask you for it. If you did not try to sign up or log in, someone may know your password: change it in your account settings.') }}
                </div>
            </div>

            <div class="footer">
                <div class="footer-brand">{{ config('app.name') }}</div>
                <div class="footer-text">{{ __('This is an automated message — please do not reply to this email.') }}</div>
            </div>
        </div>

        <p style="text-align:center; font-size:12px; color:#a1a1aa; margin-top:20px;">
            &copy; {{ date('Y') }} {{ config('app.name') }}. {{ __('All rights reserved.') }}
        </p>
    </div>
</body>
</html>
