<x-layouts::auth
    :title="__('Enter your code')"
    :panel-heading="__('Just checking it’s you.')"
    :panel-description="__('CarHub sends a code to your email when you log in on a new phone or computer, so nobody else can use your password.')"
>
    <div class="flex flex-col gap-8">
        <x-auth-header
            :title="__('Check your email')"
            :description="__('We sent a 6-digit code to :email. Type it below to finish logging in.', ['email' => $email])"
        />

        <x-auth-session-status :status="session('status')" />

        <form method="POST" action="{{ route('login.code.store') }}" class="flex flex-col gap-6">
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

            <flux:button variant="primary" type="submit" class="w-full" data-test="email-code-button">
                {{ __('Log in') }}
            </flux:button>
        </form>

        <div class="flex flex-col gap-2 text-sm text-zinc-600">
            <p>{{ __('No email? Check your spam or promotions folder. The code works for :minutes minutes.', ['minutes' => config('carhub.auth.code_minutes')]) }}</p>
            <form method="POST" action="{{ route('login.code.resend') }}">
                @csrf
                <flux:button type="submit" variant="ghost" size="sm" icon="arrow-path" data-test="resend-email-code">{{ __('Send a new code') }}</flux:button>
            </form>
            <flux:link :href="route('login')">{{ __('Use a different account') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
