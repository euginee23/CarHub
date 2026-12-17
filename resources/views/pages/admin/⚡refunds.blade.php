<?php

use App\Actions\Payments\DeclineRefundRequest;
use App\Actions\Payments\RecordRefundSent;
use App\Actions\Payments\RefundRenter;
use App\Enums\PayoutStatus;
use App\Enums\RefundRequestType;
use App\Models\Booking;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Refunds')] class extends Component {
    use WithPagination;

    /**
     * The stages of a refund, in the order an administrator works through them.
     */
    public const array TABS = ['decide', 'send', 'sent', 'declined'];

    #[Url(except: 'decide')]
    public string $tab = 'decide';

    #[Url(except: '')]
    public string $search = '';

    /**
     * The reference of a booking the administrator came to refund without a request
     * from the renter, e.g. one who phoned CarHub. Linked from Payouts and the booking
     * as ?refund=. The property is not named $refund: $wire would answer that name
     * with the property, so wire:submit="refund" would never call refund().
     */
    #[Url(as: 'refund', except: '')]
    public string $refundReference = '';

    public ?int $refundingBookingId = null;

    public string $refundReason = '';

    public ?int $decliningBookingId = null;

    public string $declineNote = '';

    public ?int $sendingRefundBookingId = null;

    public string $refundTransferReference = '';

    /**
     * The bookings at one stage of a refund, as a fresh query.
     *
     * @return Builder<Booking>
     */
    protected function atStage(string $tab): Builder
    {
        return match ($tab) {
            'send' => Booking::query()->whereNotNull('refunded_at')->whereNull('refund_sent_at'),
            'sent' => Booking::query()->whereNotNull('refund_sent_at'),
            'declined' => Booking::query()->whereNotNull('refund_request_declined_at')->whereNull('refunded_at'),
            default => Booking::withPayoutStatus(PayoutStatus::Disputed),
        };
    }

    /**
     * The refunds in the open tab: the soonest pickups first while there is work
     * to do, the latest first once it is done.
     *
     * @return LengthAwarePaginator<int, Booking>
     */
    #[Computed]
    public function refunds(): LengthAwarePaginator
    {
        $open = in_array($this->tab, ['decide', 'send'], true);

        return $this->atStage($this->tab)
            ->when(filled($this->search), fn (Builder $query) => $query->where('reference', 'like', '%'.trim($this->search).'%'))
            ->with(['vehicle', 'renter', 'company'])
            ->withCount('handoverPhotos')
            ->when($open, fn (Builder $query) => $query->oldest('pickup_at'), fn (Builder $query) => $query->latest('updated_at'))
            ->paginate(20);
    }

    /**
     * How many refunds sit at each stage, for the tabs.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        return collect(self::TABS)->mapWithKeys(fn (string $tab) => [$tab => $this->atStage($tab)->count()])->all();
    }

    /**
     * The booking named in the link the administrator followed to refund it.
     */
    #[Computed]
    public function named(): ?Booking
    {
        return blank($this->refundReference) ? null : Booking::with(['vehicle', 'renter', 'company'])->where('reference', trim($this->refundReference))->first();
    }

    /**
     * Go back to the first page whenever the tab or search changes.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'search'], true)) {
            $this->resetPage();
        }
    }

    /**
     * The booking whose renter the administrator is about to refund.
     */
    #[Computed]
    public function refunding(): ?Booking
    {
        return $this->refundingBookingId === null ? null : Booking::with(['company', 'renter', 'vehicle'])->find($this->refundingBookingId);
    }

    /**
     * Open the refund dialog for one booking.
     */
    public function startRefund(int $bookingId): void
    {
        $this->refundingBookingId = $bookingId;
        // Start from what the renter reported, if they asked for the refund themselves.
        $this->refundReason = (string) Booking::whereKey($bookingId)->value('refund_request_reason');
        $this->resetErrorBag();
        unset($this->refunding);

        Flux::modal('refund-renter')->show();
    }

    /**
     * Give the renter their whole payment back instead of paying the rental company.
     */
    public function refund(RefundRenter $refundRenter): void
    {
        $this->validate(
            ['refundReason' => ['required', 'string', 'min:5', 'max:500']],
            ['refundReason.required' => __('Say why the renter is being refunded, e.g. a family emergency, or the wrong vehicle was handed over.')],
            ['refundReason' => __('reason')],
        );

        $booking = Booking::with(['renter', 'company', 'vehicle'])->findOrFail($this->refundingBookingId);

        $refundRenter->handle($booking, Auth::user(), $this->refundReason);

        $this->reset(['refundingBookingId', 'refundReason', 'refundReference']);
        $this->tab = 'send';
        $this->resetPage();
        unset($this->refunds, $this->counts, $this->refunding, $this->named);

        Flux::modal('refund-renter')->close();
        Flux::toast(variant: 'success', text: $booking->refundAccount()
            ? __('Refund recorded. Send ₱:total to :account, then press “Send refund” to record the reference.', ['total' => number_format($booking->total), 'account' => $booking->refundAccount()->describe()])
            : __('Refund recorded. :renter was asked where to send it; you will see their account here.', ['renter' => $booking->renter->name]));
    }

    /**
     * Open the dialog to decline the renter's refund request.
     */
    public function startDecline(int $bookingId): void
    {
        $this->decliningBookingId = $bookingId;
        $this->declineNote = '';
        $this->resetErrorBag();

        Flux::modal('decline-refund')->show();
    }

    /**
     * Turn down the renter's refund request; the payout carries on.
     */
    public function declineRefund(DeclineRefundRequest $declineRefundRequest): void
    {
        $this->validate(
            ['declineNote' => ['required', 'string', 'min:5', 'max:1000']],
            ['declineNote.required' => __('Tell the renter why, e.g. the rental company showed the car was handed over in good condition.')],
            ['declineNote' => __('note')],
        );

        $declineRefundRequest->handle(Booking::with(['renter', 'company', 'vehicle'])->findOrFail($this->decliningBookingId), Auth::user(), $this->declineNote);

        $this->reset(['decliningBookingId', 'declineNote']);
        unset($this->refunds, $this->counts);

        Flux::modal('decline-refund')->close();
        Flux::toast(variant: 'success', text: __('Refund request declined. The renter and rental company were told.'));
    }

    /**
     * The booking whose refund the administrator is about to record as sent.
     */
    #[Computed]
    public function sendingRefund(): ?Booking
    {
        return $this->sendingRefundBookingId === null ? null : Booking::with(['renter', 'vehicle'])->find($this->sendingRefundBookingId);
    }

    /**
     * Open the dialog to record a refund sent to the renter's account.
     */
    public function startSendRefund(int $bookingId): void
    {
        $this->sendingRefundBookingId = $bookingId;
        $this->refundTransferReference = '';
        $this->resetErrorBag();
        unset($this->sendingRefund);

        Flux::modal('send-refund')->show();
    }

    /**
     * Record that the refund was sent to the account the renter gave, with its reference.
     */
    public function sendRefund(RecordRefundSent $recordRefundSent): void
    {
        $this->validate(
            ['refundTransferReference' => ['required', 'string', 'max:100']],
            ['refundTransferReference.required' => __('Enter the reference of the transfer, so the renter can find it.')],
        );

        $booking = Booking::with(['renter', 'vehicle'])->findOrFail($this->sendingRefundBookingId);

        $recordRefundSent->handle($booking, Auth::user(), $this->refundTransferReference);

        $this->reset(['sendingRefundBookingId', 'refundTransferReference']);
        unset($this->refunds, $this->counts, $this->sendingRefund);

        Flux::modal('send-refund')->close();
        Flux::toast(variant: 'success', text: __('Refund recorded. :renter was told where it went and the reference.', ['renter' => $booking->renter->name]));
    }
}; ?>

@php
    $tabs = [
        'decide' => __('To decide'),
        'send' => __('To send'),
        'sent' => __('Sent'),
        'declined' => __('Declined'),
    ];
    $named = $this->named;
    $namedStatus = $named?->payoutStatus();
@endphp

<div>
    <x-app.page-header
        :title="__('Refunds')"
        :description="__('Renters can ask for their money back until they have the car, for example after an emergency. CarHub still holds the payment then. Refund the whole amount or decline, then send the money to the renter’s account and record the reference.')"
    />

    <x-app.content class="space-y-6">
        @if ($named)
            <div class="rounded-2xl border-2 border-orange-300 bg-orange-50 p-5" data-test="refund-named-booking">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <flux:heading size="lg">{{ __('Refund booking :reference', ['reference' => $named->reference]) }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ $named->vehicle->name }} &middot; {{ $named->renter->name }} &middot; {{ $named->company->displayName() }} &middot; {{ $named->pickup_at->format('M j, g:i A') }}
                        </flux:text>
                        @if ($namedStatus === PayoutStatus::Disputed)
                            <flux:text class="mt-2">{{ __('The renter already asked for a refund; decide on it below.') }}</flux:text>
                        @elseif ($namedStatus !== PayoutStatus::Held)
                            <flux:text class="mt-2 font-medium text-orange-900">
                                {{ $namedStatus ? __('This booking can no longer be refunded: :status.', ['status' => mb_strtolower($namedStatus->label())]) : __('This booking has no payment to refund.') }}
                            </flux:text>
                        @else
                            <flux:text class="mt-2">{{ __('The renter has not asked. Use this when they contacted CarHub another way. They get the whole ₱:total back and are asked where to send it.', ['total' => number_format($named->total)]) }}</flux:text>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        @if ($namedStatus === PayoutStatus::Held)
                            <flux:button variant="danger" icon="arrow-uturn-left" wire:click="startRefund({{ $named->id }})" data-test="refund-named">{{ __('Refund ₱:total', ['total' => number_format($named->total)]) }}</flux:button>
                        @endif
                        <flux:button variant="ghost" wire:click="$set('refundReference', '')">{{ __('Close') }}</flux:button>
                    </div>
                </div>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-4">
            {{-- The four tabs are wider than a phone, so they scroll sideways there instead of widening the page. --}}
            <div class="-mx-1 min-w-0 max-w-full overflow-x-auto px-1 pb-1">
                <flux:radio.group wire:model.live="tab" variant="segmented" data-test="refund-tabs">
                    @foreach ($tabs as $key => $label)
                        <flux:radio :value="$key" :label="$label.' ('.$this->counts[$key].')'" />
                    @endforeach
                </flux:radio.group>
            </div>
            <div class="w-full sm:w-72">
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Booking reference')" clearable />
            </div>
        </div>

        <div class="space-y-4">
            @forelse ($this->refunds as $booking)
                @php
                    $type = $booking->refund_requested_at ? ($booking->refund_request_type ?? RefundRequestType::Other) : null;
                    $account = $booking->refundAccount();
                @endphp
                <div wire:key="refund-{{ $booking->id }}" class="rounded-2xl border border-zinc-200 bg-white p-5" data-test="refund-row">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($type)
                                    <flux:badge size="sm" :color="$type->color()" data-test="refund-type">{{ $type->label() }}</flux:badge>
                                @else
                                    <flux:badge size="sm" color="zinc">{{ __('Started by CarHub') }}</flux:badge>
                                @endif
                                <span class="text-lg font-bold text-zinc-900 tabular-nums">&#8369;{{ number_format($booking->total, 2) }}</span>
                            </div>
                            <a href="{{ route('admin.bookings.show', $booking) }}" wire:navigate class="mt-1 block font-medium text-zinc-900 hover:text-brand-700">{{ $booking->vehicle->name }} &middot; {{ $booking->reference }}</a>
                            <p class="text-sm text-zinc-600">
                                {{ __('Renter: :name', ['name' => $booking->renter->name]) }}
                                @if ($booking->renter->phone) &middot; {{ $booking->renter->phone }} @endif
                                &middot; {{ __('Company: :name', ['name' => $booking->company->displayName()]) }}
                            </p>
                            <p class="text-sm text-zinc-500">
                                {{ __('Pickup :date', ['date' => $booking->pickup_at->format('D, M j, g:i A')]) }}
                                ({{ $booking->pickup_at->isPast() ? __('passed') : $booking->pickup_at->diffForHumans() }})
                            </p>
                        </div>

                        <div class="flex flex-col items-end gap-1.5">
                            @if ($booking->payoutStatus() === PayoutStatus::Disputed)
                                <flux:button size="sm" variant="danger" icon="arrow-uturn-left" wire:click="startRefund({{ $booking->id }})" data-test="refund-renter">{{ __('Refund renter') }}</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="startDecline({{ $booking->id }})" data-test="decline-refund">{{ __('Decline request') }}</flux:button>
                            @elseif ($booking->refundAwaitingTransfer())
                                <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="startSendRefund({{ $booking->id }})" :disabled="$account === null" data-test="send-refund">{{ __('Send refund') }}</flux:button>
                            @elseif ($booking->refund_sent_at)
                                <span class="text-xs font-medium text-emerald-700">{{ __('Refund sent') }}</span>
                            @elseif ($booking->refund_request_declined_at)
                                <span class="text-xs text-zinc-500">{{ __('Declined :date', ['date' => $booking->refund_request_declined_at->format('M j, Y')]) }}</span>
                            @endif
                        </div>
                    </div>

                    <dl class="mt-4 grid gap-4 border-t border-zinc-100 pt-4 text-sm sm:grid-cols-2">
                        @if ($booking->refund_requested_at)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Renter says') }} &middot; {{ $booking->refund_requested_at->format('M j, g:i A') }}</dt>
                                <dd class="mt-1 text-zinc-900" data-test="refund-request-reason">“{{ $booking->refund_request_reason }}”</dd>
                            </div>
                        @endif
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Send the refund to') }}</dt>
                            <dd class="mt-1" data-test="refund-account">
                                @if ($account)
                                    <span class="font-semibold text-zinc-900">{{ $account->describe() }}</span>
                                @else
                                    <span class="text-amber-700">{{ __('Waiting for the renter to say where to send it.') }}</span>
                                @endif
                            </dd>
                        </div>
                        @if ($booking->refund_requested_at)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Rental company says') }}</dt>
                                <dd class="mt-1 text-zinc-700" data-test="refund-company-response">
                                    {{ $booking->refund_company_response ? '“'.$booking->refund_company_response.'”' : __('The rental company has not answered yet.') }}
                                </dd>
                            </div>
                        @endif
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Does the renter have the car?') }}</dt>
                            <dd class="mt-1" data-test="dispute-evidence">
                                <x-booking.receipt-status :booking="$booking" />
                                <p class="mt-1 text-xs text-zinc-500">
                                    {{ trans_choice('{0} No condition photos.|{1} :count condition photo.|[2,*] :count condition photos.', $booking->handover_photos_count, ['count' => $booking->handover_photos_count]) }}
                                    <a href="{{ route('admin.bookings.show', $booking) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ __('See the booking') }}</a>
                                </p>
                            </dd>
                        </div>
                        @if ($booking->refunded_at)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Refunded :date', ['date' => $booking->refunded_at->format('M j, Y')]) }}</dt>
                                <dd class="mt-1 text-zinc-700">{{ $booking->refund_reason }}</dd>
                            </div>
                        @endif
                        @if ($booking->refund_sent_at)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Sent :date', ['date' => $booking->refund_sent_at->format('M j, Y g:i A')]) }}</dt>
                                <dd class="mt-1 text-zinc-700">{{ __('Reference :reference', ['reference' => $booking->refund_reference]) }}</dd>
                            </div>
                        @endif
                        @if ($booking->refund_request_declined_at)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Why it was declined') }}</dt>
                                <dd class="mt-1 text-zinc-700">{{ $booking->refund_request_decline_note }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>
            @empty
                <div class="rounded-2xl border border-dashed border-zinc-300 px-6 py-10 text-center text-zinc-500" data-test="refunds-empty">
                    {{ match ($tab) {
                        'send' => __('No refunds waiting to be sent.'),
                        'sent' => __('No refunds sent yet.'),
                        'declined' => __('No declined refund requests.'),
                        default => __('No refund requests to decide. Renters can ask until they have the car.'),
                    } }}
                </div>
            @endforelse

            {{ $this->refunds->links() }}
        </div>

        <flux:modal name="refund-renter" class="md:w-md">
            @if ($this->refunding)
                <form wire:submit="refund" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Refund ₱:total to :renter?', ['total' => number_format($this->refunding->total, 2), 'renter' => $this->refunding->renter->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('The renter gets the whole amount back, and :company is not paid for this booking. A booking whose car was never handed over is cancelled, so the car is free again. Afterwards, send the money to the renter\'s account and press “Send refund” to record the reference.', ['company' => $this->refunding->company->displayName()]) }}</flux:text>
                    </div>
                    <p class="rounded-xl bg-zinc-50 p-4 text-sm text-zinc-700" data-test="refund-destination">
                        @if ($this->refunding->refundAccount())
                            {{ __('The renter wants it sent to :account.', ['account' => $this->refunding->refundAccount()->describe()]) }}
                        @else
                            {{ __('The renter has not said where to send it yet; they will be asked on their trip page.') }}
                        @endif
                    </p>
                    <flux:textarea wire:model="refundReason" :label="__('Reason (both sides see this)')" rows="3" :placeholder="__('e.g. The renter had a family emergency before pickup.')" data-test="refund-reason" />
                    <flux:error name="refund" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="danger" data-test="confirm-refund">{{ __('Refund renter') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal name="send-refund" class="md:w-md">
            @if ($this->sendingRefund)
                <form wire:submit="sendRefund" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Send ₱:total to :renter', ['total' => number_format($this->sendingRefund->total, 2), 'renter' => $this->sendingRefund->renter->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Send the money to the account below first, then record the transfer reference. The renter is told where it went and the reference.') }}</flux:text>
                    </div>
                    <p class="rounded-xl bg-zinc-50 p-4 font-semibold text-zinc-900" data-test="send-refund-destination">{{ $this->sendingRefund->refundAccount()?->describe() }}</p>
                    <flux:input wire:model="refundTransferReference" :label="__('Transfer reference')" :placeholder="__('e.g. GCash reference number')" data-test="refund-transfer-reference" />
                    <flux:error name="refundSent" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="confirm-send-refund">{{ __('Record refund sent') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal name="decline-refund" class="md:w-md">
            <form wire:submit="declineRefund" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Decline the refund request?') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('The payment stays with CarHub and carries on toward the rental company. The renter and the company both see your note.') }}</flux:text>
                </div>
                <flux:textarea wire:model="declineNote" :label="__('Note to the renter')" rows="3" :placeholder="__('e.g. The rental company showed the car was handed over in good condition.')" data-test="decline-note" />
                <flux:error name="refund" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="confirm-decline">{{ __('Decline request') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-app.content>
</div>
