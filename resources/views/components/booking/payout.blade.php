{{-- The rental company's share of a paid booking: held by CarHub until the renter confirms they have the vehicle, then released by an administrator. --}}
@props(['booking'])

@php
    $status = $booking->payoutStatus();
    // After a refund the payment is no longer "paid", but the renter still paid it.
    $paid = $booking->successfulPayment ?? ($booking->latestPayment?->paid_at ? $booking->latestPayment : null);
@endphp

@if ($status)
    <flux:card {{ $attributes->class('space-y-4') }} data-test="payout">
        <div class="flex items-center justify-between gap-4">
            <flux:heading>{{ __('Payout to rental company') }}</flux:heading>
            <flux:badge size="sm" :color="$status->color()">{{ $status->label() }}</flux:badge>
        </div>

        <dl class="space-y-1.5 text-sm">
            @if ($paid)
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">{{ __('Renter paid CarHub') }}</dt>
                    <dd class="text-end text-zinc-900">
                        <span class="tabular-nums">&#8369;{{ number_format($paid->amountInPesos(), 2) }}</span>
                        <span class="block text-xs text-zinc-500">{{ $paid->paid_at?->format('M j, g:i A') }} &middot; {{ $paid->methodLabel() }} &middot; {{ $paid->reference }}</span>
                    </dd>
                </div>
            @endif
            <div class="flex justify-between gap-4">
                <dt class="text-zinc-500">{{ __('CarHub service fee') }}</dt>
                <dd class="text-zinc-900 tabular-nums">&minus;&#8369;{{ number_format($booking->service_fee, 2) }}</dd>
            </div>
            <div class="flex justify-between gap-4 border-t border-zinc-100 pt-1.5">
                <dt class="font-medium text-zinc-900">{{ __('Rental company’s share') }}</dt>
                <dd class="font-semibold text-zinc-900 tabular-nums">&#8369;{{ number_format($booking->subtotal, 2) }}</dd>
            </div>
        </dl>

        <div>
            <p class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Renter has the vehicle?') }}</p>
            <x-booking.receipt-status :booking="$booking" class="mt-1.5" />
        </div>

        @if ($booking->refund_requested_at)
            <div class="rounded-xl bg-orange-50 p-3 text-sm" data-test="refund-request">
                <p class="font-medium text-orange-900">{{ __('Renter asked for a refund :date', ['date' => $booking->refund_requested_at->format('M j, g:i A')]) }}</p>
                <p class="mt-1 text-orange-800">“{{ $booking->refund_request_reason }}”</p>
                @if ($booking->refund_company_responded_at)
                    <div class="mt-2 border-t border-orange-200 pt-2" data-test="refund-company-response">
                        <p class="font-medium text-zinc-900">{{ __('Rental company\'s answer :date', ['date' => $booking->refund_company_responded_at->format('M j, g:i A')]) }}</p>
                        <p class="mt-1 text-zinc-700">“{{ $booking->refund_company_response }}”</p>
                    </div>
                @endif
                @if ($booking->refund_request_declined_at)
                    <p class="mt-2 text-zinc-700">{{ __('Declined by CarHub :date: :note', ['date' => $booking->refund_request_declined_at->format('M j'), 'note' => $booking->refund_request_decline_note]) }}</p>
                @endif
            </div>
        @endif

        @if ($booking->refunded_at)
            <div class="rounded-xl bg-red-50 p-3 text-sm" data-test="refund-granted">
                <p class="font-medium text-red-900">{{ __('Refunded to the renter :date', ['date' => $booking->refunded_at->format('M j, g:i A')]) }}</p>
                <p class="mt-1 text-red-800">{{ $booking->refund_reason }}</p>
            </div>
        @endif

        @if ($booking->payout_released_at)
            <dl class="space-y-1.5 text-sm">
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
            </dl>
        @endif

        <flux:text class="text-xs">
            @switch($status)
                @case(\App\Enums\PayoutStatus::Held)
                    {{ __('The renter’s payment is with CarHub, not the rental company yet. CarHub releases the rental company’s share once the renter confirms in CarHub that they have the vehicle. This protects renters and rental companies from scams.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Disputed)
                    {{ __('The renter asked for a refund. CarHub keeps holding the payment until an administrator refunds the renter or declines the request.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Refunded)
                    {{ __('CarHub refunded the renter, so the rental company is not paid for this booking.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Ready)
                    {{ __('The renter confirmed they have the vehicle. A CarHub administrator will now send the rental company’s share.') }}
                    @break
                @case(\App\Enums\PayoutStatus::Released)
                    {{ __('CarHub sent the rental company’s share.') }}
                    @break
            @endswitch
        </flux:text>

        {{ $slot }}
    </flux:card>
@endif
