{{-- The condition record captured at pickup and at return, with the photos each side took. --}}
@props(['booking'])

@php
    $photos = $booking->handoverPhotos->groupBy(fn ($photo) => $photo->stage->value);
@endphp

@if ($booking->picked_up_at)
    <flux:card {{ $attributes->class('space-y-4') }} data-test="handover-record">
        <flux:heading>{{ __('Handover record') }}</flux:heading>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="min-w-0 rounded-xl bg-zinc-50 p-4 text-sm">
                <p class="font-semibold text-zinc-900">{{ __('Pickup') }}</p>
                <p class="mt-1 text-zinc-600">{{ $booking->picked_up_at->format('M j, Y g:i A') }}</p>
                <p class="mt-2 text-zinc-600">{{ number_format((int) $booking->pickup_odometer) }} km &middot; {{ $booking->pickup_fuel?->label() }}</p>
                @if ($booking->pickup_notes)
                    <p class="mt-2 text-zinc-600">{{ $booking->pickup_notes }}</p>
                @endif
                <x-booking.handover-photos :booking="$booking" :photos="$photos->get(\App\Enums\HandoverStage::Pickup->value, collect())" />
            </div>

            <div class="min-w-0 rounded-xl bg-zinc-50 p-4 text-sm">
                <p class="font-semibold text-zinc-900">{{ __('Return') }}</p>
                @if ($booking->returned_at)
                    <p class="mt-1 text-zinc-600">
                        {{ $booking->returned_at->format('M j, Y g:i A') }}
                        @if ($booking->wasReturnedLate())
                            <flux:badge size="sm" color="red" class="ms-1">{{ __('Late') }}</flux:badge>
                        @endif
                    </p>
                    <p class="mt-2 text-zinc-600">{{ number_format((int) $booking->return_odometer) }} km &middot; {{ $booking->return_fuel?->label() }}</p>
                    @if ($booking->distanceDriven() !== null)
                        <p class="mt-1 text-zinc-600">{{ __(':km km driven', ['km' => number_format($booking->distanceDriven())]) }}</p>
                    @endif
                    @if ($booking->return_notes)
                        <p class="mt-2 text-zinc-600">{{ $booking->return_notes }}</p>
                    @endif
                    <x-booking.handover-photos :booking="$booking" :photos="$photos->get(\App\Enums\HandoverStage::Return->value, collect())" />
                @else
                    <p class="mt-1 text-zinc-500">{{ __('Due :date', ['date' => $booking->return_at->format('M j, Y g:i A')]) }}</p>
                @endif
            </div>
        </div>

        @if ($booking->renter_returned_at)
            <div class="min-w-0 rounded-xl border border-zinc-200 p-4 text-sm" data-test="renter-return">
                <p class="font-semibold text-zinc-900">{{ __('Renter\'s return') }}</p>
                <p class="mt-1 text-zinc-600">{{ __('The renter said they left the car back on :date.', ['date' => $booking->renter_returned_at->format('M j, Y g:i A')]) }}</p>
                @if ($booking->renter_return_notes)
                    <p class="mt-2 text-zinc-600">&ldquo;{{ $booking->renter_return_notes }}&rdquo;</p>
                @endif
                <x-booking.handover-photos :booking="$booking" :photos="$photos->get(\App\Enums\HandoverStage::RenterReturn->value, collect())" />
            </div>
        @endif
    </flux:card>
@endif
