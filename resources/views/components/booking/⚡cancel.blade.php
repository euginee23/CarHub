<?php

use App\Actions\Bookings\CancelBooking;
use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Booking $booking;

    public string $reason = '';

    /**
     * Cancel the booking for the renter, closing any payment page they opened,
     * and take them to the trip, which now shows it as cancelled.
     */
    public function cancel(CancelBooking $cancelBooking): void
    {
        Gate::authorize('cancel', $this->booking);

        $this->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $cancelBooking->handle($this->booking, Auth::user(), filled($this->reason) ? trim($this->reason) : null);

        session()->flash('status', __('Booking cancelled. Nothing was charged.'));

        $this->redirectRoute('trips.show', $this->booking, navigate: true);
    }
}; ?>

<div>
    <p class="flex items-center gap-2 font-semibold text-zinc-900">
        <flux:icon.calendar-days variant="mini" class="size-5 text-zinc-400" />
        {{ __('Plans changed?') }}
    </p>
    <p class="mt-1 text-sm leading-relaxed text-zinc-600">
        {{ $booking->status === BookingStatus::Requested
            ? __('You can withdraw your request at any time. Nothing has been charged.')
            : __('You can cancel for free until you pay. Nothing has been charged.') }}
    </p>

    <flux:modal.trigger name="cancel-booking">
        <flux:button size="sm" icon="x-mark" class="mt-3 w-full" data-test="cancel-booking">{{ __('Cancel booking') }}</flux:button>
    </flux:modal.trigger>

    <flux:modal name="cancel-booking" class="md:w-md">
        <form wire:submit="cancel" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Cancel this booking?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The rental company will be told, and the car is freed for other renters. Nothing has been charged, so there is nothing to refund.') }}</flux:text>
                @if ($booking->status === BookingStatus::AwaitingPayment)
                    <flux:text class="mt-2">{{ __('Any payment page you opened is closed, so it can no longer be paid.') }}</flux:text>
                @endif
            </div>
            <flux:textarea wire:model="reason" :label="__('Reason (optional)')" rows="3" :placeholder="__('e.g. My plans changed.')" />
            <flux:error name="booking" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Keep booking') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" data-test="confirm-cancel-booking">{{ __('Cancel booking') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
