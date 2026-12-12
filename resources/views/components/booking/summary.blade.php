{{-- The vehicle, schedule, and price breakdown of a booking. --}}
@props(['booking'])

<flux:card {{ $attributes->class('space-y-5') }}>
    <div class="space-y-3">
        <div class="flex items-center gap-4">
            <x-marketing.vehicle-image :vehicle="$booking->vehicle" :caption="false" class="aspect-[4/3] !w-24 shrink-0 rounded-lg" />
            <div class="min-w-0 flex-1">
                <flux:heading size="lg">{{ $booking->vehicle->year }} {{ $booking->vehicle->name }}</flux:heading>
                <flux:text class="mt-1">{{ $booking->pickup_location }}</flux:text>
                @if ($booking->destination)
                    <flux:text class="mt-1 text-sm" data-test="booking-destination">
                        {{ __('Going to :place', ['place' => $booking->destination]) }}
                        @if ($booking->destination_km !== null)
                            <span class="text-xs text-zinc-500">{{ __('(about :km km away)', ['km' => number_format($booking->destination_km, 1)]) }}</span>
                        @endif
                    </flux:text>
                @endif
                @if ($booking->vehicle->plate_number && in_array($booking->status, \App\Models\Booking::PAID, true))
                    <flux:text class="mt-1 text-sm" data-test="booking-plate">
                        {{ __('Plate') }} <span class="rounded bg-zinc-100 px-1.5 py-0.5 font-mono font-semibold text-zinc-900">{{ $booking->vehicle->plate_number }}</span>
                        <span class="text-xs text-zinc-500">{{ __('— check it matches the car you get') }}</span>
                    </flux:text>
                @endif
            </div>
        </div>
        {{-- On its own line so long statuses fit the narrow sidebars; they wrap rather than spill if they still don't. --}}
        <flux:badge size="sm" :color="$booking->status->color()" class="max-w-full !whitespace-normal leading-snug">{{ $booking->status->label() }}</flux:badge>
    </div>

    <dl class="grid grid-cols-2 gap-4 text-sm">
        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Pickup') }}</dt>
            <dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $booking->pickup_at->format('D, M j, Y') }}</dd>
            <dd class="text-zinc-500">{{ $booking->pickup_at->format('g:i A') }}</dd>
        </div>
        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Return') }}</dt>
            <dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $booking->return_at->format('D, M j, Y') }}</dd>
            <dd class="text-zinc-500">{{ $booking->return_at->format('g:i A') }}</dd>
        </div>
    </dl>

    <div class="space-y-2 border-t border-zinc-100 pt-4 text-sm dark:border-zinc-700">
        <div class="flex justify-between text-zinc-600 dark:text-zinc-300">
            <span>&#8369;{{ number_format($booking->daily_rate) }} &times; {{ trans_choice('{1} :count day|[2,*] :count days', $booking->days, ['count' => $booking->days]) }}</span>
            <span>&#8369;{{ number_format($booking->rentSubtotal()) }}</span>
        </div>
        @if ($booking->out_of_area_fee > 0)
            <div class="flex justify-between text-zinc-600 dark:text-zinc-300" data-test="out-of-area-fee">
                <span>{{ __('Out-of-area fee') }}</span>
                <span>&#8369;{{ number_format($booking->out_of_area_fee) }}</span>
            </div>
        @endif
        <div class="flex justify-between text-zinc-600 dark:text-zinc-300">
            <span>{{ __('Service fee') }}</span>
            <span>&#8369;{{ number_format($booking->service_fee) }}</span>
        </div>
        <div class="flex justify-between border-t border-zinc-100 pt-2 font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white">
            <span>{{ __('Total') }}</span>
            <span>&#8369;{{ number_format($booking->total) }}</span>
        </div>
    </div>

    @if ($booking->excess_distance_fee > 0)
        <flux:callout :variant="$booking->owesExcessDistanceFee() ? 'warning' : 'success'" icon="map" data-test="excess-distance-fee">
            <flux:callout.heading>{{ __('Extra distance fee: ₱:amount', ['amount' => number_format($booking->excess_distance_fee)]) }}</flux:callout.heading>
            <flux:callout.text>
                {{ $booking->owesExcessDistanceFee()
                    ? __('The GPS tracker placed the car :km km from the pickup point, beyond the agreed area. This is paid to the rental company.', ['km' => number_format((float) $booking->farthest_km, 1)])
                    : __('Paid to the rental company :date.', ['date' => $booking->excess_fee_settled_at?->format('M j, Y')]) }}
            </flux:callout.text>
        </flux:callout>
    @endif

    <flux:text class="text-xs">{{ __('Reference :reference', ['reference' => $booking->reference]) }}</flux:text>
</flux:card>
