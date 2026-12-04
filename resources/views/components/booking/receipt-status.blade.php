{{-- Whether the renter has the vehicle: confirmed by them, handed over and waiting on them, or not handed over yet. --}}
@props(['booking'])

<div {{ $attributes->class('min-w-0') }}>
    @if ($booking->renter_confirmed_pickup_at)
        <flux:badge size="sm" color="green" icon="check-circle" data-test="receipt-yes">{{ __('Yes — renter has the car') }}</flux:badge>
        <p class="mt-1 text-xs text-zinc-500">
            {{ __('Confirmed :date', ['date' => $booking->renter_confirmed_pickup_at->format('M j, g:i A')]) }}
            @unless ($booking->picked_up_at)
                &middot; {{ __('handover not recorded by the company') }}
            @endunless
        </p>
    @elseif ($booking->picked_up_at)
        <flux:badge size="sm" color="amber" icon="clock" data-test="receipt-waiting">{{ __('Waiting for renter to confirm') }}</flux:badge>
        <p class="mt-1 text-xs text-zinc-500">{{ __('Handed over :date', ['date' => $booking->picked_up_at->format('M j, g:i A')]) }}</p>
    @elseif ($booking->pickup_at->isPast())
        <flux:badge size="sm" color="amber" icon="clock" data-test="receipt-waiting">{{ __('Waiting for renter to confirm') }}</flux:badge>
        <p class="mt-1 text-xs text-zinc-500">{{ __('Pickup was :date · handover not recorded', ['date' => $booking->pickup_at->format('M j, g:i A')]) }}</p>
    @else
        <flux:badge size="sm" color="zinc" icon="key" data-test="receipt-not-handed-over">{{ __('Not handed over yet') }}</flux:badge>
        <p class="mt-1 text-xs text-zinc-500">{{ __('Pickup :date', ['date' => $booking->pickup_at->format('M j, g:i A')]) }}</p>
    @endif
</div>
