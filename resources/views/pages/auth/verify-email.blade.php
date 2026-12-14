<x-layouts::auth
    :title="__('Email verification')"
    :panel-heading="__('One code and you are in.')"
    :panel-description="__('Verifying your email keeps your account recoverable and lets rental companies know your contact details are real.')"
>
    <div class="flex flex-col gap-8">
        <x-auth-header
            :title="__('Verify your email address')"
            :description="__('We sent a 6-digit code to :email. Type it below to finish setting up your account.', ['email' => auth()->user()->email])"
        />

        @if (session('status') === 'verification-code-sent')
            <p class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm/6 font-medium text-emerald-800">
                {{ __('A new code is on its way to your email.') }}
            </p>
        @endif

        <form method="POST" action="{{ route('verification.code') }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="code"
                :label="__('6-digit code')"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="7"
                required
                autofocus
                placeholder="123456"
                class:input="text-center text-2xl font-semibold tracking-[0.4em]"
                data-test="email-code-input"
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="verify-email-button">
                {{ __('Verify email') }}
            </flux:button>
        </form>

        <div class="flex flex-col gap-3">
            <p class="text-sm text-zinc-600">{{ __('No email? Check your spam or promotions folder. The code works for :minutes minutes.', ['minutes' => config('carhub.auth.code_minutes')]) }}</p>

            <form method="POST" action="{{ route('verification.code.resend') }}">
                @csrf
                <flux:button type="submit" class="w-full" icon="arrow-path" data-test="resend-email-code">
                    {{ __('Send a new code') }}
                </flux:button>
            </form>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button variant="ghost" type="submit" class="w-full cursor-pointer text-sm" data-test="logout-button">
                    {{ __('Log out') }}
                </flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>
