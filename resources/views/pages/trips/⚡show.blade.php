<?php

use App\Actions\Bookings\ConfirmVehicleReceived;
use App\Actions\Bookings\MarkVehicleReturned;
use App\Actions\Bookings\RequestRefund;
use App\Actions\Bookings\SetRefundAccount;
use App\Actions\Reviews\SubmitReview;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundRequestType;
use App\Livewire\Forms\TransferAccountForm;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Trip details')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public Booking $booking;

    public int $rating = 0;

    public string $comment = '';

    public string $refundRequestType = '';

    public string $refundRequestReason = '';

    /**
     * The GCash, Maya or bank account a refund should be sent to.
     */
    public TransferAccountForm $refundAccount;

    public bool $changingRefundAccount = false;

    public string $returnNote = '';

    /**
     * Photos of the car as the renter leaves it, in case of a damage dispute later.
     *
     * @var array<int, TemporaryUploadedFile>
     */
    public array $renterReturnPhotos = [];

    /**
     * Load the renter's booking.
     */
    public function mount(Booking $booking): void
    {
        Gate::authorize('checkout', $booking);

        $this->booking = $booking->load(['vehicle.coverPhoto', 'company', 'statusChanges.actor', 'contract', 'successfulPayment', 'latestPayment', 'review.reviewer', 'handoverPhotos']);

        $this->refundAccount->fillFromAccount($this->booking->refundAccount());
    }

    /**
     * Whether a payment is out with the gateway and the page should watch for it
     * clearing (the webhook confirms the booking in the background).
     */
    public function isConfirmingPayment(): bool
    {
        return $this->booking->status === BookingStatus::AwaitingPayment
            && $this->booking->latestPayment?->status === PaymentStatus::Pending
            && filled($this->booking->latestPayment->provider_checkout_id);
    }

    /**
     * The renter, before they have the car, asks for their money back: an emergency
     * means they can no longer use the booking, or they did not get the car, or it
     * is the wrong or a broken one. CarHub keeps holding it until an administrator decides.
     */
    public function requestRefund(RequestRefund $requestRefund): void
    {
        Gate::authorize('requestRefund', $this->booking);

        $this->validate(
            [
                'refundRequestType' => ['required', Rule::enum(RefundRequestType::class)],
                'refundRequestReason' => ['required', 'string', 'min:5', 'max:1000'],
            ],
            [
                'refundRequestType.required' => __('Choose why you are asking for a refund.'),
                'refundRequestReason.required' => __('Tell CarHub what happened, e.g. a family emergency, or you did not get the car.'),
            ],
            ['refundRequestType' => __('why'), 'refundRequestReason' => __('what happened')],
        );

        $requestRefund->handle(
            $this->booking,
            Auth::user(),
            RefundRequestType::from($this->refundRequestType),
            $this->refundRequestReason,
            $this->refundAccount->toAccount(),
        );

        $this->reset('refundRequestType', 'refundRequestReason');

        Flux::modal('request-refund')->close();
        Flux::toast(variant: 'success', text: __('Refund request sent. CarHub keeps holding your payment while it looks into this.'));
    }

    /**
     * Say, or correct, which account the refund should be sent to.
     */
    public function saveRefundAccount(SetRefundAccount $setRefundAccount): void
    {
        $setRefundAccount->handle($this->booking, Auth::user(), $this->refundAccount->toAccount());

        $this->changingRefundAccount = false;

        Flux::toast(variant: 'success', text: __('Saved. CarHub sends your refund to this account.'));
    }

    /**
     * The renter confirms they have the vehicle, which lets CarHub release the
     * payment it has been holding to the rental company.
     */
    public function confirmReceipt(ConfirmVehicleReceived $confirmVehicleReceived): void
    {
        Gate::authorize('confirmReceipt', $this->booking);

        $confirmVehicleReceived->handle($this->booking, Auth::user());

        Flux::toast(variant: 'success', text: __('Thanks for confirming. CarHub will now pay the rental company.'));
    }

    /**
     * The renter left the car and its keys back with the rental company.
     */
    public function markReturned(MarkVehicleReturned $markVehicleReturned): void
    {
        Gate::authorize('markReturned', $this->booking);

        $this->validate([
            'returnNote' => ['nullable', 'string', 'max:1000'],
            'renterReturnPhotos' => ['array', 'max:'.HandoverPhoto::MAX_PER_STAGE],
            'renterReturnPhotos.*' => ['image', 'max:'.HandoverPhoto::MAX_UPLOAD_KILOBYTES],
        ], [
            'renterReturnPhotos.max' => __('Add up to :count photos.', ['count' => HandoverPhoto::MAX_PER_STAGE]),
            'renterReturnPhotos.*.image' => __('Each photo must be an image, such as a JPG or PNG.'),
            'renterReturnPhotos.*.max' => __('Each photo must be 8 MB or smaller.'),
        ]);

        $markVehicleReturned->handle($this->booking, Auth::user(), $this->returnNote, $this->renterReturnPhotos);

        $this->reset(['returnNote', 'renterReturnPhotos']);
        $this->booking->load('handoverPhotos');

        Flux::toast(variant: 'success', text: __('The rental company was told you returned the car. They will inspect it and close the rental.'));
    }

    /**
     * Take back a return photo before it is sent.
     */
    public function discardRenterReturnPhoto(int $index): void
    {
        unset($this->renterReturnPhotos[$index]);
        $this->renterReturnPhotos = array_values($this->renterReturnPhotos);
    }

    /**
     * Rate the completed rental.
     */
    public function submitReview(SubmitReview $submitReview): void
    {
        Gate::authorize('review', $this->booking);

        $this->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], ['rating.between' => __('Choose between 1 and 5 stars.')]);

        $submitReview->handle($this->booking, Auth::user(), $this->rating, filled($this->comment) ? $this->comment : null);

        $this->booking->load('review.reviewer');
        $this->reset(['rating', 'comment']);

        Flux::toast(variant: 'success', text: __('Thanks for your review!'));
    }
}; ?>

<div @if ($this->isConfirmingPayment()) wire:poll.10s data-test="payment-poll" @endif>
    <x-app.page-header
        :title="$booking->vehicle->year.' '.$booking->vehicle->name"
        :description="__('Trip :reference', ['reference' => $booking->reference])"
        :back="route('trips.index')"
        :back-label="__('My trips')"
    />

    <x-app.content width="5xl" class="space-y-6">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif

        @switch($booking->status)
            @case(BookingStatus::Requested)
                <flux:callout icon="clock" :heading="__('Waiting for the rental company')">
                    <flux:callout.text>{{ __('The rental company has been notified. Meanwhile you can accept the rental terms and verify your IDs so you are ready once they approve.') }}</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button :href="route('trips.checkout', $booking)" wire:navigate>{{ __('Get ready') }}</flux:button>
                    </x-slot>
                </flux:callout>
                @break
            @case(BookingStatus::Approved)
                <flux:callout variant="success" icon="check-circle" :heading="__('Approved — finish checkout')">
                    <flux:callout.text>{{ __('Accept the terms, verify two IDs, and sign the rental contract to continue to payment.') }}</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button variant="primary" :href="route('trips.checkout', $booking)" wire:navigate>{{ __('Continue checkout') }}</flux:button>
                    </x-slot>
                </flux:callout>
                @break
            @case(BookingStatus::AwaitingPayment)
                <flux:callout icon="credit-card" :heading="__('Contract signed — payment is next')">
                    <flux:callout.text>{{ __('Your booking is held for you. Complete payment to confirm it.') }}</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button variant="primary" :href="route('trips.checkout', $booking)" wire:navigate>{{ __('Go to payment') }}</flux:button>
                    </x-slot>
                </flux:callout>
                @break
            @case(BookingStatus::Confirmed)
                <flux:callout variant="success" icon="check-badge" :heading="__('Your booking is confirmed')">
                    <flux:callout.text>{{ __('Pick up the :vehicle on :date at the pin below. Bring the two IDs you verified.', ['vehicle' => $booking->vehicle->name, 'date' => $booking->pickup_at->format('D, M j, g:i A')]) }}</flux:callout.text>
                    <flux:callout.text>{{ __('CarHub holds your payment. Once you have the car, confirm it below. Only then is the rental company paid.') }}</flux:callout.text>
                    @can('requestRefund', $booking)
                        <flux:callout.text data-test="refund-before-pickup">{{ __('Can’t make it anymore, like an emergency? You can ask for a refund until you get the car.') }}</flux:callout.text>
                        <x-slot name="actions">
                            <flux:modal.trigger name="request-refund">
                                <flux:button size="sm" icon="arrow-uturn-left">{{ __('Request a refund') }}</flux:button>
                            </flux:modal.trigger>
                        </x-slot>
                    @endcan
                </flux:callout>
                @break
            @case(BookingStatus::Ongoing)
                <flux:callout icon="map-pin" :heading="__('You are on your trip')">
                    <flux:callout.text>{{ __('Return the :vehicle by :date with the same fuel level.', ['vehicle' => $booking->vehicle->name, 'date' => $booking->return_at->format('D, M j, g:i A')]) }}</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button :href="route('bookings.tracking', $booking)" wire:navigate>{{ __('Full-screen map') }}</flux:button>
                    </x-slot>
                </flux:callout>
                @break
            @case(BookingStatus::Completed)
                <flux:callout variant="success" icon="check-circle" :heading="__('Trip complete')">
                    <flux:callout.text>{{ __('Thanks for renting with CarHub.') }}</flux:callout.text>
                </flux:callout>
                @break
            @case(BookingStatus::Expired)
                <flux:callout variant="danger" icon="clock" :heading="__('This booking expired')">
                    <flux:callout.text>{{ $booking->statusChanges->last()?->note }}</flux:callout.text>
                </flux:callout>
                @break
            @case(BookingStatus::Declined)
                <flux:callout variant="danger" icon="x-circle" :heading="__('The rental company declined this request')">
                    <flux:callout.text>{{ $booking->decline_reason }}</flux:callout.text>
                </flux:callout>
                @break
        @endswitch

        @can('confirmReceipt', $booking)
            <div class="space-y-4 rounded-2xl border-2 border-amber-300 bg-amber-50 p-5" data-test="confirm-receipt">
                <div>
                    <flux:heading size="lg">{{ __('Do you have the :vehicle?', ['vehicle' => $booking->vehicle->name]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ $booking->picked_up_at
                            ? __('The rental company recorded the handover on :date. CarHub is holding your payment and only pays the rental company once you confirm you have the car and its keys.', ['date' => $booking->picked_up_at->format('M j, g:i A')])
                            : __('CarHub is holding your payment and only pays the rental company once you confirm you have the car and its keys.') }}
                    </flux:text>
                    <p class="mt-2 flex items-start gap-2 text-sm font-medium text-amber-900">
                        <flux:icon.exclamation-triangle variant="mini" class="mt-0.5 size-4 shrink-0" />
                        {{ __('Only press this once the car and its keys are in your hands. Never press it just because someone asks you to.') }}
                    </p>
                    <p class="mt-1 text-sm text-amber-900" data-test="refund-lock-notice">
                        {{ __('Once you confirm, the booking can no longer be refunded. If something is wrong with the car, ask for a refund instead.') }}
                    </p>
                </div>
                <flux:error name="receipt" />
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <flux:button
                        variant="primary"
                        icon="check"
                        wire:click="confirmReceipt"
                        wire:confirm="{{ __('Do you have the car and its keys with you now? CarHub will then pay the rental company, and this booking can no longer be refunded.') }}"
                        class="w-full sm:w-auto"
                        data-test="confirm-receipt-button"
                    >
                        {{ __('Yes, I have the car') }}
                    </flux:button>
                    @can('requestRefund', $booking)
                        <flux:modal.trigger name="request-refund">
                            <flux:button variant="ghost" icon="exclamation-triangle" class="w-full sm:w-auto" data-test="request-refund-button">{{ __('Request a refund') }}</flux:button>
                        </flux:modal.trigger>
                    @endcan
                </div>
            </div>
        @elseif ($booking->renter_confirmed_pickup_at)
            <flux:text class="flex items-center gap-2 text-sm" data-test="receipt-confirmed">
                <flux:icon.check-circle variant="mini" class="size-5 shrink-0 text-emerald-600" />
                {{ __('You confirmed you have the car on :date.', ['date' => $booking->renter_confirmed_pickup_at->format('M j, g:i A')]) }}
            </flux:text>
        @endif

        @if ($booking->refund_sent_at)
            <flux:callout variant="success" icon="check-circle" :heading="__('CarHub sent your ₱:total refund', ['total' => number_format($booking->total)])" data-test="refund-sent">
                <flux:callout.text>{{ __('Sent to :account on :date.', ['account' => $booking->refundAccount()?->describe(), 'date' => $booking->refund_sent_at->format('M j, Y g:i A')]) }}</flux:callout.text>
                <flux:callout.text>{{ __('Transfer reference: :reference', ['reference' => $booking->refund_reference]) }}</flux:callout.text>
            </flux:callout>
        @elseif ($booking->refunded_at)
            <flux:callout variant="danger" icon="arrow-uturn-left" :heading="__('CarHub is refunding your ₱:total', ['total' => number_format($booking->total)])" data-test="refund-granted">
                <flux:callout.text>{{ __('Reason: :reason', ['reason' => $booking->refund_reason]) }}</flux:callout.text>
                <flux:callout.text>{{ __('CarHub sends it to the account below and notifies you with the transfer reference.') }}</flux:callout.text>
            </flux:callout>
        @elseif ($booking->hasOpenRefundRequest())
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('You asked for a refund')" data-test="refund-requested">
                @if ($booking->refund_request_type)
                    <flux:callout.text><flux:badge size="sm" :color="$booking->refund_request_type->color()">{{ $booking->refund_request_type->label() }}</flux:badge></flux:callout.text>
                @endif
                <flux:callout.text>“{{ $booking->refund_request_reason }}”</flux:callout.text>
                <flux:callout.text>{{ __('CarHub is looking into it and keeps holding your payment, so the rental company is not paid meanwhile. You will be notified of the decision.') }}</flux:callout.text>
            </flux:callout>
        @elseif ($booking->refund_request_declined_at)
            <flux:callout icon="information-circle" :heading="__('CarHub declined your refund request')" data-test="refund-declined">
                <flux:callout.text>{{ $booking->refund_request_decline_note }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($booking->hasOpenRefundRequest() || $booking->refundAwaitingTransfer())
            <div class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-5" data-test="refund-account">
                @if ($changingRefundAccount || $booking->refundAccount() === null)
                    <form wire:submit="saveRefundAccount" class="space-y-4">
                        <div>
                            <flux:heading>{{ __('Where should CarHub send your refund?') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('Give a GCash, Maya or bank account in your name. Only you and CarHub see it.') }}</flux:text>
                        </div>
                        <x-payments.account-fields :form="$refundAccount" model="refundAccount" />
                        <flux:error name="refundAccount" />
                        <div class="flex justify-end gap-2">
                            @if ($booking->refundAccount())
                                <flux:button variant="ghost" wire:click="$set('changingRefundAccount', false)">{{ __('Cancel') }}</flux:button>
                            @endif
                            <flux:button type="submit" variant="primary" data-test="save-refund-account">{{ __('Save refund account') }}</flux:button>
                        </div>
                    </form>
                @else
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <flux:text>{{ __('Your refund goes to') }}</flux:text>
                            <p class="font-semibold text-zinc-900" data-test="refund-account-on-file">{{ $booking->refundAccount()->describe() }}</p>
                        </div>
                        <flux:button size="sm" icon="pencil-square" wire:click="$set('changingRefundAccount', true)" data-test="change-refund-account">{{ __('Change') }}</flux:button>
                    </div>
                @endif
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="space-y-6">
                <x-booking.progress :booking="$booking" />

                @if ($booking->status === BookingStatus::Ongoing && $booking->left_area_at)
                    <flux:callout variant="warning" icon="map" data-test="left-area-notice">
                        <flux:callout.heading>{{ __('You are beyond the area you booked') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('The GPS tracker placed the car :km km from the pickup point; your booking covers :paid km. Each extra km costs ₱:rate there and back, paid to the rental company when you return the car.', [
                                'km' => number_format((float) $booking->farthest_km, 1),
                                'paid' => number_format((float) $booking->paidReachKm(), 1),
                                'rate' => number_format($booking->vehicle->out_of_area_rate_per_km),
                            ]) }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if ($booking->status === BookingStatus::Ongoing)
                    <flux:card class="space-y-4">
                        <flux:heading size="lg">{{ __('Live map') }}</flux:heading>
                        <livewire:tracking.live-map :booking="$booking" :compact="true" />
                    </flux:card>
                @endif

                @if ($booking->status === BookingStatus::Ongoing)
                    <flux:card class="space-y-4" data-test="return-steps">
                        <div>
                            <flux:heading size="lg">{{ __('Returning the car') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('Due back :date. Returns more than an hour late are marked late on your trip.', ['date' => $booking->return_at->format('D, M j, g:i A')]) }}</flux:text>
                        </div>

                        <ol class="space-y-3 text-sm text-zinc-700">
                            @foreach ([
                                __('Bring the car back to :place, where you picked it up.', ['place' => $booking->pickup_location]),
                                $booking->pickup_fuel
                                    ? __('Refuel it to the level it had at pickup: :fuel.', ['fuel' => mb_strtolower($booking->pickup_fuel->label())])
                                    : __('Refuel it to the level it had at pickup.'),
                                __('Take all your belongings, and hand the keys to the rental company.'),
                                __('Take photos of the car as you leave it: all four sides and the dashboard. They protect you if a fault is reported later.'),
                                __('Tap "I\'ve returned the car". The rental company inspects it, records the return with its own photos, and the rental closes.'),
                            ] as $step)
                                <li class="flex gap-3">
                                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-bold text-brand-700">{{ $loop->iteration }}</span>
                                    <span>{{ $step }}</span>
                                </li>
                            @endforeach
                        </ol>

                        @if ($booking->renter_returned_at)
                            <flux:callout variant="success" icon="check-circle" data-test="renter-returned">
                                <flux:callout.heading>{{ __('You told the rental company you returned the car') }}</flux:callout.heading>
                                <flux:callout.text>{{ __('On :date. They will inspect it and record the return, and you will be notified when the rental closes.', ['date' => $booking->renter_returned_at->format('M j, g:i A')]) }}</flux:callout.text>
                            </flux:callout>
                        @elseif (auth()->user()->can('markReturned', $booking))
                            <form
                                wire:submit="markReturned"
                                class="space-y-4 border-t border-zinc-100 pt-4"
                                x-data="{ photosUploading: false, photosProgress: 0 }"
                                x-on:livewire-upload-start="if ($event.target.id === 'renter-return-photos') { photosUploading = true; photosProgress = 0 }"
                                x-on:livewire-upload-progress="if ($event.target.id === 'renter-return-photos') photosProgress = $event.detail.progress"
                                x-on:livewire-upload-finish="if ($event.target.id === 'renter-return-photos') photosUploading = false"
                                x-on:livewire-upload-error="if ($event.target.id === 'renter-return-photos') photosUploading = false"
                                x-on:livewire-upload-cancel="if ($event.target.id === 'renter-return-photos') photosUploading = false"
                            >
                                <x-booking.photo-input
                                    model="renterReturnPhotos"
                                    id="renter-return-photos"
                                    :files="$renterReturnPhotos"
                                    discard="discardRenterReturnPhoto"
                                    :title="__('Photos of the car as you leave it (recommended)')"
                                    :hint="__('All four sides and the dashboard (odometer and fuel). Up to :count photos.', ['count' => HandoverPhoto::MAX_PER_STAGE])"
                                />
                                <flux:textarea wire:model="returnNote" :label="__('Note for the rental company (optional)')" rows="2" :placeholder="__('e.g. Keys left with the guard at the office.')" />
                                <flux:error name="return" />
                                <flux:button
                                    type="submit"
                                    variant="primary"
                                    icon="key"
                                    wire:confirm="{{ __('Have you left the car and its keys with the rental company?') }}"
                                    x-bind:disabled="photosUploading"
                                    data-test="mark-returned"
                                >
                                    {{ __('I\'ve returned the car') }}
                                </flux:button>
                            </form>
                        @endif
                    </flux:card>
                @endif

                <x-booking.summary :booking="$booking" />

                <x-booking.handover :booking="$booking" />

                @if ($booking->review)
                    <x-booking.review :review="$booking->review" />
                @elseif (auth()->user()->can('review', $booking))
                    <flux:card class="space-y-4">
                        <div>
                            <flux:heading size="lg">{{ __('Rate your trip') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('Your rating helps other renters choose and helps rental companies improve.') }}</flux:text>
                        </div>
                        <form wire:submit="submitReview" class="space-y-4">
                            <div class="flex items-center gap-1" role="radiogroup" aria-label="{{ __('Rating') }}">
                                @for ($star = 1; $star <= 5; $star++)
                                    <button
                                        type="button"
                                        wire:click="$set('rating', {{ $star }})"
                                        role="radio"
                                        aria-checked="{{ $rating === $star ? 'true' : 'false' }}"
                                        aria-label="{{ trans_choice('{1} :count star|[2,*] :count stars', $star, ['count' => $star]) }}"
                                        class="rounded p-0.5 transition hover:scale-110"
                                    >
                                        <svg @class(['size-8', 'text-amber-400' => $star <= $rating, 'text-zinc-300' => $star > $rating]) viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                            <path d="M12 2.5 15 9l7 .8-5.2 4.7 1.5 6.9L12 17.9 5.7 21.4l1.5-6.9L2 9.8 9 9l3-6.5Z" />
                                        </svg>
                                    </button>
                                @endfor
                            </div>
                            <flux:error name="rating" />
                            <flux:textarea wire:model="comment" :label="__('Feedback (optional)')" rows="3" :placeholder="__('How was the vehicle and the handover?')" />
                            <flux:button type="submit" variant="primary" data-test="submit-review">{{ __('Submit review') }}</flux:button>
                        </form>
                    </flux:card>
                @endif

                @if (in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Ongoing], true) && $booking->vehicle->latitude !== null)
                    @php($pin = ['lat' => $booking->vehicle->latitude, 'lng' => $booking->vehicle->longitude])
                    <flux:card class="space-y-3" data-test="pickup-point">
                        <flux:heading>{{ $booking->status === BookingStatus::Ongoing ? __('Return point') : __('Pickup point') }}</flux:heading>
                        <flux:text>{{ $booking->pickup_location }}</flux:text>
                        <div wire:ignore x-data="pickupAreaMap({ latitude: {{ $pin['lat'] }}, longitude: {{ $pin['lng'] }}, exact: true })">
                            <div x-ref="map" class="z-0 h-64 w-full overflow-hidden rounded-xl border border-zinc-200"></div>
                        </div>

                        {{-- Distance from the renter's phone to the pin, worked out in the browser; nothing is sent anywhere. --}}
                        <div
                            x-data="{
                                distance: null,
                                locating: false,
                                failed: false,
                                locate() {
                                    if (! navigator.geolocation) { this.failed = true; return; }
                                    this.locating = true;
                                    this.failed = false;
                                    navigator.geolocation.getCurrentPosition(({ coords }) => {
                                        const rad = (degrees) => degrees * Math.PI / 180;
                                        const dLat = rad({{ $pin['lat'] }} - coords.latitude);
                                        const dLng = rad({{ $pin['lng'] }} - coords.longitude);
                                        const a = Math.sin(dLat / 2) ** 2 + Math.cos(rad(coords.latitude)) * Math.cos(rad({{ $pin['lat'] }})) * Math.sin(dLng / 2) ** 2;
                                        this.distance = 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
                                        this.locating = false;
                                    }, () => { this.locating = false; this.failed = true; }, { enableHighAccuracy: true, timeout: 10000 });
                                },
                            }"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <flux:button
                                size="sm"
                                variant="primary"
                                icon="map"
                                :href="'https://www.google.com/maps/dir/?api=1&destination='.$pin['lat'].','.$pin['lng']"
                                target="_blank"
                                data-test="pickup-directions"
                            >
                                {{ __('Get directions') }}
                            </flux:button>
                            <flux:button size="sm" icon="map-pin" x-on:click="locate()" x-bind:disabled="locating">{{ __('How far am I?') }}</flux:button>
                            <flux:button size="sm" variant="ghost" :href="'https://www.openstreetmap.org/?mlat='.$pin['lat'].'&mlon='.$pin['lng'].'#map=17/'.$pin['lat'].'/'.$pin['lng']" target="_blank">
                                {{ __('Open in maps') }}
                            </flux:button>
                            <p x-show="distance !== null" x-cloak class="w-full text-sm text-zinc-600">
                                {{ __('You are about') }} <span class="font-semibold text-zinc-900" x-text="distance < 1 ? Math.round(distance * 1000) + ' m' : distance.toFixed(1) + ' km'"></span> {{ __('away, in a straight line.') }}
                            </p>
                            <p x-show="failed" x-cloak class="w-full text-sm text-red-600">{{ __('We could not get your location. Allow location access and try again.') }}</p>
                        </div>
                    </flux:card>
                @endif

                @if ($booking->contract)
                    <flux:card class="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <flux:heading>{{ __('Rental contract :number', ['number' => $booking->contract->contract_number]) }}</flux:heading>
                            <flux:text class="mt-1">
                                {{ $booking->contract->isSigned() ? __('Signed :date', ['date' => $booking->contract->renter_signed_at->format('M j, Y g:i A')]) : __('Not signed yet') }}
                            </flux:text>
                        </div>
                        <flux:button :href="route('bookings.contract', $booking)" target="_blank" icon="document-text">{{ __('View contract') }}</flux:button>
                    </flux:card>
                @endif
            </div>

            <div class="space-y-6">
                @if (auth()->user()->can('raiseSafetyAlert', $booking) || $booking->safetyAlerts()->exists())
                    <livewire:booking.safety :booking="$booking" />
                @endif

                <flux:card>
                    <flux:heading>{{ __('Rental company') }}</flux:heading>
                    <flux:text class="mt-2">{{ $booking->company->displayName() }}</flux:text>
                    @if (in_array($booking->status, [BookingStatus::Confirmed, BookingStatus::Ongoing], true))
                        <flux:text>{{ $booking->company->phone }}</flux:text>
                    @endif
                </flux:card>

                <x-booking.payment :booking="$booking" />

                <x-booking.timeline :booking="$booking" />

                @can('cancel', $booking)
                    <flux:card>
                        <livewire:booking.cancel :booking="$booking" wire:key="cancel-booking" />
                    </flux:card>
                @endcan
            </div>
        </div>

        <flux:modal name="request-refund" class="md:w-md">
            <form wire:submit="requestRefund" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Request a refund') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('CarHub still holds your ₱:total. An administrator reviews your request. If approved, the full amount is sent to your account below and the booking is cancelled. The rental company is told.', ['total' => number_format($booking->total)]) }}</flux:text>
                </div>
                <flux:radio.group wire:model="refundRequestType" :label="__('Why are you asking?')" variant="cards" class="flex-col" data-test="refund-request-type">
                    @foreach (RefundRequestType::cases() as $option)
                        <flux:radio :value="$option->value" :label="$option->label()" :description="$option->description()" />
                    @endforeach
                </flux:radio.group>
                <flux:textarea wire:model="refundRequestReason" :label="__('Tell CarHub what happened')" rows="3" :placeholder="__('e.g. A family emergency came up and I can no longer travel on these dates.')" data-test="refund-request-reason" />
                <x-payments.account-fields :form="$refundAccount" model="refundAccount" :legend="__('If refunded, send it to')" />
                <flux:error name="refundRequest" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" data-test="send-refund-request">{{ __('Send refund request') }}</flux:button>
                </div>
            </form>
        </flux:modal>

    </x-app.content>
</div>
