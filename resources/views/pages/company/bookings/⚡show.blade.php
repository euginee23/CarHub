<?php

use App\Actions\Bookings\ApproveBooking;
use App\Actions\Bookings\CompleteRental;
use App\Actions\Bookings\DeclineBooking;
use App\Actions\Bookings\RespondToRefundRequest;
use App\Actions\Bookings\SettleExcessDistanceFee;
use App\Actions\Bookings\StartRental;
use App\Enums\BookingStatus;
use App\Enums\FuelLevel;
use Illuminate\Validation\Rule;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Booking')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public Booking $booking;

    public string $declineReason = '';

    public string $refundResponse = '';

    public string $pickupOdometer = '';

    public string $pickupFuel = 'full';

    public string $pickupNotes = '';

    /**
     * Photos of the vehicle's condition, and any faults, as it is handed over.
     *
     * @var array<int, TemporaryUploadedFile>
     */
    public array $pickupPhotos = [];

    public string $returnOdometer = '';

    public string $returnFuel = 'full';

    public string $returnNotes = '';

    /**
     * Photos of the vehicle's condition, and any new faults, as it comes back.
     *
     * @var array<int, TemporaryUploadedFile>
     */
    public array $returnPhotos = [];

    /**
     * Load a booking on one of the rental company's vehicles.
     */
    public function mount(Booking $booking): void
    {
        Gate::authorize('manage', $booking);

        $this->booking = $booking;
        $this->loadRelations();
    }

    /**
     * Other requests that would be declined automatically if this one is approved.
     */
    #[Computed]
    public function competingRequests(): int
    {
        if ($this->booking->status !== BookingStatus::Requested) {
            return 0;
        }

        return Booking::whereBelongsTo($this->booking->vehicle)
            ->whereKeyNot($this->booking->id)
            ->where('status', BookingStatus::Requested)
            ->overlapping($this->booking->pickup_at, $this->booking->return_at)
            ->count();
    }

    /**
     * What the renter still has to do after approval, so the rental company can
     * see the booking is moving even though it has no action to take.
     *
     * @return array<int, array{label: string, done: bool}>
     */
    #[Computed]
    public function renterCheckout(): array
    {
        return [
            ['label' => __('Rental terms accepted'), 'done' => $this->booking->hasAcceptedTerms()],
            ['label' => __('Two IDs verified'), 'done' => $this->booking->renter->hasVerifiedIdentity()],
            ['label' => __('Rental contract signed'), 'done' => (bool) $this->booking->contract?->isSigned()],
            ['label' => __('Payment received'), 'done' => false],
        ];
    }

    /**
     * Accept the request.
     */
    public function approve(ApproveBooking $approveBooking): void
    {
        Gate::authorize('manage', $this->booking);

        $approveBooking->handle($this->booking, Auth::user());

        $this->loadRelations();
        unset($this->competingRequests);

        Flux::toast(variant: 'success', text: __('Request approved. The renter can now complete checkout.'));
    }

    /**
     * Turn down the request.
     */
    public function decline(DeclineBooking $declineBooking): void
    {
        Gate::authorize('manage', $this->booking);

        $this->validate(['declineReason' => ['required', 'string', 'min:5', 'max:500']]);

        $declineBooking->handle($this->booking, Auth::user(), $this->declineReason);

        $this->reset('declineReason');
        $this->loadRelations();

        Flux::modal('decline-booking')->close();
        Flux::toast(variant: 'success', text: __('Request declined.'));
    }

    /**
     * Hand the vehicle over to the renter and start the rental.
     */
    public function releaseVehicle(StartRental $startRental): void
    {
        Gate::authorize('manage', $this->booking);

        $this->validate([
            'pickupOdometer' => ['required', 'integer', 'min:0', 'max:9999999'],
            'pickupFuel' => ['required', Rule::enum(FuelLevel::class)],
            'pickupNotes' => ['nullable', 'string', 'max:1000'],
            ...$this->photoRules('pickupPhotos'),
        ], $this->photoMessages('pickupPhotos'), ['pickupOdometer' => __('odometer reading'), 'pickupFuel' => __('fuel level'), 'pickupPhotos' => __('photos')]);

        $startRental->handle($this->booking, Auth::user(), (int) $this->pickupOdometer, FuelLevel::from($this->pickupFuel), filled($this->pickupNotes) ? $this->pickupNotes : null, $this->pickupPhotos);

        $this->reset('pickupPhotos');

        $this->loadRelations();

        Flux::toast(variant: 'success', text: __('Vehicle released. The rental has started.'));
    }

    /**
     * Take the vehicle back and close the rental.
     */
    public function recordReturn(CompleteRental $completeRental): void
    {
        Gate::authorize('manage', $this->booking);

        $this->validate([
            'returnOdometer' => ['required', 'integer', 'min:0', 'max:9999999'],
            'returnFuel' => ['required', Rule::enum(FuelLevel::class)],
            'returnNotes' => ['nullable', 'string', 'max:1000'],
            ...$this->photoRules('returnPhotos'),
        ], $this->photoMessages('returnPhotos'), ['returnOdometer' => __('odometer reading'), 'returnFuel' => __('fuel level'), 'returnPhotos' => __('photos')]);

        $completeRental->handle($this->booking, Auth::user(), (int) $this->returnOdometer, FuelLevel::from($this->returnFuel), filled($this->returnNotes) ? $this->returnNotes : null, $this->returnPhotos);

        $this->reset('returnPhotos');

        $this->loadRelations();

        Flux::toast(variant: 'success', text: __('Return recorded. The rental is complete.'));
    }

    /**
     * Record that the renter paid the extra distance fee at return.
     */
    public function settleExcessFee(SettleExcessDistanceFee $settleExcessDistanceFee): void
    {
        Gate::authorize('settleExcessFee', $this->booking);

        $settleExcessDistanceFee->handle($this->booking, Auth::user());

        $this->loadRelations();

        Flux::toast(variant: 'success', text: __('Extra distance fee recorded as paid.'));
    }

    /**
     * Tell CarHub the company's side of the renter's refund request.
     */
    public function respondToRefund(RespondToRefundRequest $respondToRefundRequest): void
    {
        Gate::authorize('respondToRefund', $this->booking);

        $this->validate(
            ['refundResponse' => ['required', 'string', 'min:5', 'max:1000']],
            ['refundResponse.required' => __('Tell CarHub what happened, e.g. when and where you handed the car over.')],
            ['refundResponse' => __('your answer')],
        );

        $respondToRefundRequest->handle($this->booking, Auth::user(), $this->refundResponse);

        $this->reset('refundResponse');
        $this->loadRelations();

        Flux::toast(variant: 'success', text: __('Thanks. CarHub will weigh your answer before deciding.'));
    }

    /**
     * Take back a pickup photo before it is saved.
     */
    public function discardPickupPhoto(int $index): void
    {
        unset($this->pickupPhotos[$index]);
        $this->pickupPhotos = array_values($this->pickupPhotos);
    }

    /**
     * Take back a return photo before it is saved.
     */
    public function discardReturnPhoto(int $index): void
    {
        unset($this->returnPhotos[$index]);
        $this->returnPhotos = array_values($this->returnPhotos);
    }

    /**
     * At least one photo of the vehicle's condition, so both sides have a record.
     *
     * @return array<string, array<int, string>>
     */
    protected function photoRules(string $property): array
    {
        return [
            $property => ['required', 'array', 'min:1', 'max:'.HandoverPhoto::MAX_PER_STAGE],
            $property.'.*' => ['image', 'max:'.HandoverPhoto::MAX_UPLOAD_KILOBYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function photoMessages(string $property): array
    {
        return [
            $property.'.required' => __('Take at least one photo of the car\'s condition.'),
            $property.'.max' => __('Add up to :count photos.', ['count' => HandoverPhoto::MAX_PER_STAGE]),
            $property.'.*.image' => __('Each photo must be an image, such as a JPG or PNG.'),
            $property.'.*.max' => __('Each photo must be 8 MB or smaller.'),
        ];
    }

    /**
     * Refresh the booking and everything shown alongside it.
     */
    protected function loadRelations(): void
    {
        $this->booking->refresh()->load(['vehicle.coverPhoto', 'vehicle.gpsDevice', 'renter', 'statusChanges.actor', 'contract', 'successfulPayment', 'latestPayment', 'review', 'handoverPhotos']);
    }
}; ?>

<div>
    <x-app.page-header
        :title="$booking->vehicle->year.' '.$booking->vehicle->name"
        :description="__('Booking :reference', ['reference' => $booking->reference])"
        :back="route('company.bookings.index')"
        :back-label="__('Booking requests')"
    />

    <x-app.content width="5xl" class="space-y-6">
        <flux:error name="booking" />

        <x-booking.progress :booking="$booking" />

        <livewire:booking.safety-alerts :booking="$booking" />

        @if ($booking->status === BookingStatus::Ongoing && $booking->left_area_at)
            <flux:callout variant="warning" icon="map" data-test="left-area-notice">
                <flux:callout.heading>{{ __('The car left the agreed travel area') }}</flux:callout.heading>
                <flux:callout.text>
                    {{ __('Since :date. The farthest the GPS tracker placed it is :km km from the pickup point. CarHub works out the extra distance fee when you record the return.', [
                        'date' => $booking->left_area_at->format('M j, g:i A'),
                        'km' => number_format((float) $booking->farthest_km, 1),
                    ]) }}
                </flux:callout.text>
            </flux:callout>
        @endif

        @can('settleExcessFee', $booking)
            <flux:card class="flex flex-wrap items-center justify-between gap-4 border-amber-300" data-test="settle-excess-fee">
                <div>
                    <flux:heading size="lg">{{ __('Collect ₱:amount for the extra distance', ['amount' => number_format($booking->excess_distance_fee)]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('The GPS tracker placed the car :km km from the pickup point; the renter paid for :paid km. Collect the fee from the renter, then record it here.', [
                            'km' => number_format((float) $booking->farthest_km, 1),
                            'paid' => number_format((float) $booking->paidReachKm(), 1),
                        ]) }}
                    </flux:text>
                </div>
                <flux:button variant="primary" wire:click="settleExcessFee" wire:confirm="{{ __('Record that the renter paid the extra distance fee?') }}">{{ __('Mark as paid') }}</flux:button>
            </flux:card>
        @endcan

        @can('respondToRefund', $booking)
            <flux:card class="space-y-4 border-orange-300" data-test="answer-refund-request">
                <div>
                    <flux:heading size="lg">{{ __(':name asked CarHub for a refund', ['name' => $booking->renter->name]) }}</flux:heading>
                    @if ($booking->refund_request_type)
                        <flux:badge size="sm" class="mt-1" :color="$booking->refund_request_type->color()" data-test="refund-type">{{ $booking->refund_request_type->label() }}</flux:badge>
                    @endif
                    <flux:text class="mt-1">&ldquo;{{ $booking->refund_request_reason }}&rdquo;</flux:text>
                    <flux:text class="mt-2">{{ __('CarHub holds your payout until an administrator decides. If you already handed the car over, tell CarHub your side. The administrator also checks:') }}</flux:text>
                    <ul class="mt-2 list-inside list-disc text-sm text-zinc-600">
                        <li>
                            {{ $booking->renter_confirmed_pickup_at
                                ? __('The renter confirmed in CarHub that they had the car on :date.', ['date' => $booking->renter_confirmed_pickup_at->format('M j, g:i A')])
                                : __('The renter has not confirmed in CarHub that they had the car.') }}
                        </li>
                        <li>{{ trans_choice('{0} No condition photos were taken.|{1} :count condition photo from the handover.|[2,*] :count condition photos from the handover.', $booking->handoverPhotos->count(), ['count' => $booking->handoverPhotos->count()]) }}</li>
                        <li>{{ __('The GPS trip, if the car has a tracker.') }}</li>
                    </ul>
                </div>
                <form wire:submit="respondToRefund" class="space-y-3">
                    <flux:textarea wire:model="refundResponse" :label="__('Your side')" rows="3" :placeholder="__('e.g. The renter picked up the car at 9:10 AM on Dec 5 and drove off with it.')" />
                    <flux:error name="refundResponse" />
                    <flux:button type="submit" variant="primary" data-test="send-refund-response">{{ __('Send to CarHub') }}</flux:button>
                </form>
            </flux:card>
        @endcan

        @if ($booking->status === BookingStatus::Confirmed)
            <flux:card class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Hand over the vehicle') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Pickup is :date. Check the renter\'s ID matches :name, then photograph the car, note any faults, and record the odometer and fuel level as you hand over the keys.', ['date' => $booking->pickup_at->format('D, M j, g:i A'), 'name' => $booking->renter->name]) }}
                    </flux:text>
                    <flux:text class="mt-2">
                        {{ $booking->renterConfirmedPickup()
                            ? __('The renter already confirmed in CarHub that they have the car, so CarHub will release your ₱:amount. Record the handover here too.', ['amount' => number_format($booking->subtotal)])
                            : __('The renter paid CarHub. CarHub holds your ₱:amount until the renter confirms in CarHub that they have the car. Record the handover here when you give them the keys.', ['amount' => number_format($booking->subtotal)]) }}
                    </flux:text>
                </div>
                <form
                    wire:submit="releaseVehicle"
                    class="space-y-4"
                    x-data="{ photosUploading: false, photosProgress: 0 }"
                    x-on:livewire-upload-start="if ($event.target.id === 'pickup-photos') { photosUploading = true; photosProgress = 0 }"
                    x-on:livewire-upload-progress="if ($event.target.id === 'pickup-photos') photosProgress = $event.detail.progress"
                    x-on:livewire-upload-finish="if ($event.target.id === 'pickup-photos') photosUploading = false"
                    x-on:livewire-upload-error="if ($event.target.id === 'pickup-photos') photosUploading = false"
                    x-on:livewire-upload-cancel="if ($event.target.id === 'pickup-photos') photosUploading = false"
                >
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="pickupOdometer" type="number" min="0" :label="__('Odometer (km)')" />
                        <flux:select wire:model="pickupFuel" :label="__('Fuel level')">
                            @foreach (FuelLevel::cases() as $level)
                                <flux:select.option :value="$level->value">{{ $level->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <x-booking.photo-input model="pickupPhotos" id="pickup-photos" :files="$pickupPhotos" discard="discardPickupPhoto" />
                    <flux:textarea wire:model="pickupNotes" :label="__('Faults and condition notes (optional)')" rows="2" :placeholder="__('Existing scratches, dents, items in the car…')" />
                    <flux:error name="handover" />
                    <flux:button type="submit" variant="primary" data-test="release-vehicle" x-bind:disabled="photosUploading">{{ __('Release vehicle') }}</flux:button>
                </form>
            </flux:card>
        @elseif ($booking->status === BookingStatus::Ongoing)
            <flux:card class="space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <flux:heading size="lg">{{ __('Vehicle is out on the trip') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Due back :date. Record the return when you get the keys back.', ['date' => $booking->return_at->format('D, M j, g:i A')]) }}</flux:text>
                        <flux:text class="mt-1">
                            {{ $booking->renterConfirmedPickup()
                                ? __('The renter confirmed they have the car. CarHub will release your ₱:amount.', ['amount' => number_format($booking->subtotal)])
                                : __('CarHub is waiting for the renter to confirm they have the car before releasing your ₱:amount.', ['amount' => number_format($booking->subtotal)]) }}
                        </flux:text>
                    </div>
                    <flux:button :href="route('bookings.tracking', $booking)" icon="map-pin" wire:navigate>{{ __('Live tracking') }}</flux:button>
                </div>
                @if ($booking->renter_returned_at)
                    <flux:callout variant="warning" icon="key" data-test="renter-returned-notice">
                        <flux:callout.heading>{{ __('The renter says they returned the car') }}</flux:callout.heading>
                        <flux:callout.text>{{ __(':name said on :date that they left the car back with you. Inspect it, photograph any new faults, and record the return below.', ['name' => $booking->renter->name, 'date' => $booking->renter_returned_at->format('M j, g:i A')]) }}</flux:callout.text>
                    </flux:callout>
                @endif
                <form
                    wire:submit="recordReturn"
                    class="space-y-4"
                    x-data="{ photosUploading: false, photosProgress: 0 }"
                    x-on:livewire-upload-start="if ($event.target.id === 'return-photos') { photosUploading = true; photosProgress = 0 }"
                    x-on:livewire-upload-progress="if ($event.target.id === 'return-photos') photosProgress = $event.detail.progress"
                    x-on:livewire-upload-finish="if ($event.target.id === 'return-photos') photosUploading = false"
                    x-on:livewire-upload-error="if ($event.target.id === 'return-photos') photosUploading = false"
                    x-on:livewire-upload-cancel="if ($event.target.id === 'return-photos') photosUploading = false"
                >
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="returnOdometer" type="number" :min="$booking->pickup_odometer ?? 0" :label="__('Odometer (km)')" />
                        <flux:select wire:model="returnFuel" :label="__('Fuel level')">
                            @foreach (FuelLevel::cases() as $level)
                                <flux:select.option :value="$level->value">{{ $level->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <x-booking.photo-input model="returnPhotos" id="return-photos" :files="$returnPhotos" discard="discardReturnPhoto" />
                    <flux:textarea wire:model="returnNotes" :label="__('Faults and condition notes (optional)')" rows="2" :placeholder="__('New damage, cleanliness, anything to follow up…')" />
                    <flux:error name="handover" />
                    <flux:button type="submit" variant="primary" data-test="record-return" x-bind:disabled="photosUploading">{{ __('Record return') }}</flux:button>
                </form>
            </flux:card>
        @elseif ($booking->status === BookingStatus::Completed)
            <flux:card class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <flux:heading>{{ __('Rental complete') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('Trip history is kept for 30 days in case anything needs checking.') }}</flux:text>
                </div>
                <flux:button :href="route('bookings.tracking', $booking)" icon="map" wire:navigate>{{ __('Trip route') }}</flux:button>
            </flux:card>
        @elseif (in_array($booking->status, [BookingStatus::Approved, BookingStatus::AwaitingPayment], true))
            <flux:card class="space-y-4" data-test="waiting-for-renter">
                <div>
                    <flux:heading size="lg">{{ __('Waiting for :name to finish checkout', ['name' => $booking->renter->name]) }}</flux:heading>
                    <flux:text class="mt-1">{{ __('You approved this request, so there is nothing for you to do yet. The renter accepts the rental terms, signs the contract, and pays on CarHub. We will notify you once the booking is confirmed.') }}</flux:text>
                </div>
                <ul class="grid gap-2 sm:grid-cols-2">
                    @foreach ($this->renterCheckout as $step)
                        <li class="flex items-center gap-2 text-sm">
                            @if ($step['done'])
                                <flux:icon.check-circle variant="mini" class="size-5 shrink-0 text-emerald-600" />
                            @else
                                <flux:icon.clock variant="mini" class="size-5 shrink-0 text-zinc-400" />
                            @endif
                            <span @class(['text-zinc-900' => $step['done'], 'text-zinc-500' => ! $step['done']])>{{ $step['label'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </flux:card>
        @endif

        @if ($booking->status === BookingStatus::Requested)
            <flux:card class="space-y-4">
                <flux:heading size="lg">{{ __(':name wants to rent your :vehicle', ['name' => $booking->renter->name, 'vehicle' => $booking->vehicle->name]) }}</flux:heading>
                @if ($booking->renter_notes)
                    <flux:text>&ldquo;{{ $booking->renter_notes }}&rdquo;</flux:text>
                @endif
                @if ($this->competingRequests > 0)
                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.text>{{ trans_choice('{1} Approving will decline :count other request for overlapping dates.|[2,*] Approving will decline :count other requests for overlapping dates.', $this->competingRequests, ['count' => $this->competingRequests]) }}</flux:callout.text>
                    </flux:callout>
                @endif
                <div class="flex gap-2">
                    <flux:button variant="primary" wire:click="approve" data-test="approve-booking">{{ __('Approve') }}</flux:button>
                    <flux:modal.trigger name="decline-booking">
                        <flux:button variant="danger">{{ __('Decline') }}</flux:button>
                    </flux:modal.trigger>
                </div>
            </flux:card>
        @endif

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="space-y-6">
                @if ($booking->status === BookingStatus::Ongoing)
                    <flux:card class="space-y-4">
                        <flux:heading size="lg">{{ __('Where the vehicle is now') }}</flux:heading>
                        <livewire:tracking.live-map :booking="$booking" :compact="true" />
                    </flux:card>
                @endif

                <x-booking.summary :booking="$booking" />

                <x-booking.handover :booking="$booking" />

                @if ($booking->review)
                    <x-booking.review :review="$booking->review" />
                @endif

                @if ($booking->contract)
                    <flux:card class="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <flux:heading>{{ __('Rental contract :number', ['number' => $booking->contract->contract_number]) }}</flux:heading>
                            <flux:text class="mt-1">{{ $booking->contract->isSigned() ? __('Signed by the renter') : __('Waiting for the renter to sign') }}</flux:text>
                        </div>
                        <flux:button :href="route('bookings.contract', $booking)" target="_blank" icon="document-text">{{ __('View contract') }}</flux:button>
                    </flux:card>
                @endif
            </div>

            <div class="space-y-6">
                @if ($booking->payoutStatus())
                    <x-booking.payout :booking="$booking" />
                @else
                    <x-booking.payment :booking="$booking" />
                @endif

                <flux:card class="space-y-2">
                    <flux:heading>{{ __('Renter') }}</flux:heading>
                    <flux:text>{{ $booking->renter->name }}</flux:text>
                    @if ($booking->renter->hasVerifiedIdentity())
                        <flux:badge size="sm" color="green" icon="check-badge">{{ __('Two IDs verified') }}</flux:badge>
                    @else
                        <flux:badge size="sm" color="zinc">{{ __('IDs not yet verified') }}</flux:badge>
                    @endif
                    @if (in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Ongoing], true))
                        <flux:text>{{ $booking->renter->phone }}</flux:text>
                    @endif
                    <flux:text class="pt-2 text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Valid IDs') }}</flux:text>
                    <x-identity.renter-ids :renter="$booking->renter" />
                </flux:card>

                <x-booking.timeline :booking="$booking" />
            </div>
        </div>

        <flux:modal name="decline-booking" class="md:w-md">
            <form wire:submit="decline" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Decline this request?') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('The renter will see your reason.') }}</flux:text>
                </div>
                <flux:textarea wire:model="declineReason" :label="__('Reason')" rows="3" :placeholder="__('e.g. The vehicle is in for repairs that week.')" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">{{ __('Decline') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-app.content>
</div>
