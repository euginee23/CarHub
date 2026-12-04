{{-- The rental company's share of a paid booking: held by CarHub until the renter confirms they have the vehicle, then released by an administrator. --}}
@props(['booking'])

@php($status = $booking->payoutStatus())

@if ($status)
    <flux:card {{ $attributes->class('space-y-3') }} data-test="payout">
        <div class="flex items-center justify-between gap-4">
            <flux:heading>{{ __('Payout to rental company') }}</flux:heading>
            <flux:badge size="sm" :color="$status->color()">{{ $status->label() }}</flux:badge>
        </div>

        <dl class="space-y-1.5 text-sm">
            <div class="flex justify-between gap-4">
                <dt class="text-zinc-500">{{ __('Rental company’s share') }}</dt>
                <dd class="font-medium text-zinc-900 tabular-nums">&#8369;{{ number_format($booking->subtotal, 2) }}</dd>
            </div>
            <div class="flex justify-between gap-4">
                <dt class="text-zinc-500">{{ __('CarHub service fee') }}</dt>
                <dd class="text-zinc-900 tabular-nums">&#8369;{{ number_format($booking->service_fee, 2) }}</dd>
            </div>
            <div class="flex justify-between gap-4">
                <dt class="text-zinc-500">{{ __('Renter has the vehicle') }}</dt>
                <dd class="text-end text-zinc-900">{{ $booking->renter_confirmed_pickup_at?->format('M j, Y g:i A') ?? __('Not confirmed yet') }}</dd>
            </div>
            @if ($booking->payout_released_at)
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">{{ __('Released') }}</dt>
                    <dd class="text-end text-zinc-900">{{ $booking->payout_released_at->format('M j, Y g:i A') }}</dd>
                </div>
                @if ($booking->payout_reference)
                    <div class="flex justify-between gap-4">
                        <dt class="text-zinc-500">{{ __('Transfer reference') }}</dt>
                        <dd class="min-w-0 break-all text-end text-zinc-900">{{ $booking->payout_reference }}</dd>
                    </div>
                @endif
            @endif
        </dl>

        <flux:text class="text-xs">
            @switch($status)
                @case(\App\Enums\PayoutStatus::Held)
                    {{ __('CarHub holds the payment until the renter confirms in CarHub that they have the vehicle. This protects renters and rental companies from scams.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Ready)
                    {{ __('The renter confirmed they have the vehicle. A CarHub administrator will release the payment to the rental company.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Released)
                    {{ __('CarHub sent the rental company’s share.') }}
                    @break
            @endswitch
        </flux:text>

        {{ $slot }}
    </flux:card>
@endif
