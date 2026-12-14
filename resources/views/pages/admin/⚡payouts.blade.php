<?php

use App\Actions\Bookings\RemindRenterToConfirmPickup;
use App\Actions\Payments\DeclineRefundRequest;
use App\Actions\Payments\RecordRefundSent;
use App\Actions\Payments\RefundRenter;
use App\Actions\Payments\ReleasePayout;
use App\Enums\PayoutStatus;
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

new #[Title('Payouts')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $search = '';

    public ?int $releasingBookingId = null;

    public string $transferReference = '';

    public ?int $refundingBookingId = null;

    public string $refundReason = '';

    public ?int $decliningBookingId = null;

    public ?int $sendingRefundBookingId = null;

    public string $refundTransferReference = '';

    public string $declineNote = '';

    /**
     * Paid bookings matching the filters, applied to a fresh query.
     *
     * @return Builder<Booking>
     */
    protected function filtered(): Builder
    {
        $status = PayoutStatus::tryFrom($this->status);

        return Booking::query()
            ->when(
                $status,
                fn (Builder $query, PayoutStatus $status) => $query->withPayoutStatus($status),
                fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereIn('status', Booking::PAID)->orWhereNotNull('payout_released_at')->orWhereNotNull('refunded_at')),
            )
            ->when(filled($this->search), fn (Builder $query) => $query->where('reference', 'like', '%'.trim($this->search).'%'));
    }

    /**
     * The payouts matching the filters: ready ones first, then the newest pickups.
     *
     * @return LengthAwarePaginator<int, Booking>
     */
    #[Computed]
    public function bookings(): LengthAwarePaginator
    {
        return $this->filtered()
            ->with(['vehicle', 'renter', 'company', 'latestPayment'])
            ->withCount('handoverPhotos')
            // Refund requests first, then payouts ready to release.
            ->orderByRaw('case when refunded_at is null and payout_released_at is null and refund_requested_at is not null and refund_request_declined_at is null then 0 when refunded_at is null and payout_released_at is null and renter_confirmed_pickup_at is not null then 1 else 2 end')
            ->latest('pickup_at')
            ->paginate(20);
    }

    /**
     * How many payouts, and how much money, sit at each stage.
     *
     * @return array<string, array{count: int, amount: int}>
     */
    #[Computed]
    public function totals(): array
    {
        return collect(PayoutStatus::cases())->mapWithKeys(fn (PayoutStatus $status) => [$status->value => [
            'count' => Booking::withPayoutStatus($status)->count(),
            // Refunds give back the renter's whole payment; the other stages are the company's share.
            'amount' => (int) Booking::withPayoutStatus($status)->sum($status === PayoutStatus::Refunded ? 'total' : 'subtotal'),
        ]])->all();
    }

    /**
     * The booking whose payout the administrator is about to release.
     */
    #[Computed]
    public function releasing(): ?Booking
    {
        return $this->releasingBookingId === null ? null : Booking::with(['company', 'vehicle'])->find($this->releasingBookingId);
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
     * Go back to the first page whenever the filters change.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'search'], true)) {
            $this->resetPage();
        }
    }

    /**
     * Open the release dialog for one booking.
     */
    public function startRelease(int $bookingId): void
    {
        $this->releasingBookingId = $bookingId;
        $this->transferReference = '';
        $this->resetErrorBag();
        unset($this->releasing);

        Flux::modal('release-payout')->show();
    }

    /**
     * Ask the renter, by notification and email, to confirm they have the vehicle.
     */
    public function remindRenter(int $bookingId, RemindRenterToConfirmPickup $remindRenter): void
    {
        $booking = Booking::with(['renter', 'vehicle'])->findOrFail($bookingId);

        $remindRenter->handle($booking, Auth::user());

        Flux::toast(variant: 'success', text: __('Reminder sent to :renter.', ['renter' => $booking->renter->name]));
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
     * Settle a dispute by refunding the renter instead of paying the rental company.
     */
    public function refund(RefundRenter $refundRenter): void
    {
        $this->validate(
            ['refundReason' => ['required', 'string', 'min:5', 'max:500']],
            ['refundReason.required' => __('Say why the renter is being refunded, e.g. the wrong vehicle was handed over.')],
            ['refundReason' => __('reason')],
        );

        $booking = Booking::with(['renter', 'company', 'vehicle'])->findOrFail($this->refundingBookingId);

        $refundRenter->handle($booking, Auth::user(), $this->refundReason);

        $this->reset(['refundingBookingId', 'refundReason']);
        unset($this->bookings, $this->totals, $this->refunding);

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
        unset($this->bookings, $this->totals);

        Flux::modal('decline-refund')->close();
        Flux::toast(variant: 'success', text: __('Refund request declined. The renter and rental company were told.'));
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
        unset($this->bookings, $this->sendingRefund);

        Flux::modal('send-refund')->close();
        Flux::toast(variant: 'success', text: __('Refund recorded. :renter was told where it went and the reference.', ['renter' => $booking->renter->name]));
    }

    /**
     * Record that the rental company's share was sent.
     */
    public function release(ReleasePayout $releasePayout): void
    {
        $this->validate(
            ['transferReference' => ['required', 'string', 'max:100']],
            ['transferReference.required' => __('Enter the reference of the transfer, so the rental company can find it.')],
        );

        $booking = Booking::findOrFail($this->releasingBookingId);

        $releasePayout->handle($booking, Auth::user(), $this->transferReference);

        $this->reset(['releasingBookingId', 'transferReference']);
        unset($this->bookings, $this->totals, $this->releasing);

        Flux::modal('release-payout')->close();
        Flux::toast(variant: 'success', text: __('Payout released to :company.', ['company' => $booking->company->displayName()]));
    }
}; ?>

<div>
    <x-app.page-header
        :title="__('Payouts')"
        :description="__('CarHub holds each rental company’s share until the renter confirms they have the vehicle. Send the money, then release it here. If something went wrong, refund the renter instead.')"
    />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <x-dashboard.stat
                :label="__('Refund requested')"
                :value="number_format($this->totals['disputed']['count'])"
                :hint="'₱'.number_format($this->totals['disputed']['amount']).' '.__('— refund or decline')"
                :tone="$this->totals['disputed']['count'] > 0 ? 'attention' : 'default'"
                data-test="disputed-total"
            />
            <x-dashboard.stat
                :label="__('Ready to release')"
                :value="number_format($this->totals['ready']['count'])"
                :hint="'₱'.number_format($this->totals['ready']['amount']).' '.__('— renter has the vehicle')"
                :tone="$this->totals['ready']['count'] > 0 ? 'attention' : 'default'"
            />
            <x-dashboard.stat
                :label="__('Held by CarHub')"
                :value="number_format($this->totals['held']['count'])"
                :hint="'₱'.number_format($this->totals['held']['amount']).' '.__('— waiting for the renter to confirm')"
            />
            <x-dashboard.stat
                :label="__('Released')"
                :value="number_format($this->totals['released']['count'])"
                :hint="'₱'.number_format($this->totals['released']['amount']).' '.__('paid out to rental companies')"
            />
            <x-dashboard.stat
                :label="__('Refunded')"
                :value="number_format($this->totals['refunded']['count'])"
                :hint="'₱'.number_format($this->totals['refunded']['amount']).' '.__('given back to renters')"
            />
        </div>

        <div class="grid gap-4 sm:grid-cols-[1fr_14rem]">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Booking reference')" clearable />
            <flux:select wire:model.live="status">
                <flux:select.option value="">{{ __('Any payout status') }}</flux:select.option>
                @foreach (PayoutStatus::cases() as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <flux:error name="reminder" />

        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:px-6">
            <flux:table :paginate="$this->bookings">
                <flux:table.columns>
                    <flux:table.column>{{ __('Booking') }}</flux:table.column>
                    <flux:table.column>{{ __('Rental company') }}</flux:table.column>
                    <flux:table.column>{{ __('Renter has the vehicle?') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Payout') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->bookings as $booking)
                        @php($payout = $booking->payoutStatus())
                        <flux:table.row :key="$booking->id" data-test="payout-row">
                            <flux:table.cell>
                                <a href="{{ route('admin.bookings.show', $booking) }}" wire:navigate class="font-medium text-zinc-900 hover:text-brand-700">{{ $booking->vehicle->name }}</a>
                                <div class="text-xs text-zinc-500">{{ $booking->reference }} &middot; {{ $booking->pickup_at->format('M j') }} &ndash; {{ $booking->return_at->format('M j') }}</div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="text-zinc-900">{{ $booking->company->displayName() }}</div>
                                <div class="text-xs text-zinc-500">{{ $booking->company->phone ?: $booking->company->email }}</div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <x-booking.receipt-status :booking="$booking" />
                                <div class="text-xs text-zinc-500">{{ __('Renter: :name', ['name' => $booking->renter->name]) }}</div>
                            </flux:table.cell>
                            <flux:table.cell align="end" class="font-medium text-zinc-900 tabular-nums">&#8369;{{ number_format($booking->subtotal, 2) }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($payout)
                                    <flux:badge size="sm" :color="$payout->color()">{{ $payout->label() }}</flux:badge>
                                @endif
                                @if ($booking->payout_released_at)
                                    <div class="mt-1 max-w-56 text-xs text-zinc-500">{{ $booking->payout_released_at->format('M j, Y') }}@if ($booking->payout_destination) &middot; {{ $booking->payout_destination }}@endif @if ($booking->payout_reference) &middot; {{ __('Ref. :reference', ['reference' => $booking->payout_reference]) }}@endif</div>
                                @elseif ($booking->refunded_at)
                                    <div class="mt-1 max-w-56 text-xs text-zinc-500">{{ $booking->refunded_at->format('M j, Y') }} &middot; {{ $booking->refund_reason }}</div>
                                    <div class="mt-1 max-w-56 text-xs text-zinc-700" data-test="refund-account">
                                        @if ($booking->refund_sent_at)
                                            {{ __('Sent :date to :account · Ref. :reference', ['date' => $booking->refund_sent_at->format('M j, Y'), 'account' => $booking->refundAccount()?->describe(), 'reference' => $booking->refund_reference]) }}
                                        @elseif ($booking->refundAccount())
                                            {{ __('Send to :account', ['account' => $booking->refundAccount()->describe()]) }}
                                        @else
                                            <span class="text-amber-700">{{ __('Waiting for the renter to say where to send it.') }}</span>
                                        @endif
                                    </div>
                                @elseif ($payout === PayoutStatus::Disputed)
                                    <div class="mt-1 max-w-56 text-xs text-orange-700" data-test="refund-request-reason">“{{ $booking->refund_request_reason }}”</div>
                                    @if ($booking->refundAccount())
                                        <div class="mt-1 max-w-56 text-xs text-zinc-700" data-test="refund-account">{{ __('Refund to: :account', ['account' => $booking->refundAccount()->describe()]) }}</div>
                                    @endif
                                    @if ($booking->refund_company_response)
                                        <div class="mt-1 max-w-56 text-xs text-zinc-700" data-test="refund-company-response">{{ __('Company: “:response”', ['response' => $booking->refund_company_response]) }}</div>
                                    @else
                                        <div class="mt-1 max-w-56 text-xs text-zinc-500">{{ __('The rental company has not answered yet.') }}</div>
                                    @endif
                                    <div class="mt-1 max-w-56 text-xs text-zinc-500" data-test="dispute-evidence">
                                        @if ($booking->renter_confirmed_pickup_at)
                                            <span class="font-medium text-red-700">{{ __('Renter confirmed having the car :date.', ['date' => $booking->renter_confirmed_pickup_at->format('M j, g:i A')]) }}</span>
                                        @endif
                                        {{ trans_choice('{0} No condition photos.|{1} :count condition photo.|[2,*] :count condition photos.', $booking->handover_photos_count, ['count' => $booking->handover_photos_count]) }}
                                        <a href="{{ route('admin.bookings.show', $booking) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ __('See the evidence') }}</a>
                                    </div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <div class="flex flex-col items-end gap-1.5">
                                    @switch($payout)
                                        @case(PayoutStatus::Ready)
                                            <flux:button size="sm" variant="primary" icon="banknotes" wire:click="startRelease({{ $booking->id }})" data-test="release-payout">{{ __('Release payment') }}</flux:button>
                                            <span class="text-xs text-zinc-500">{{ __('Renter confirmed: no refunds') }}</span>
                                            @break
                                        @case(PayoutStatus::Held)
                                            <flux:button size="sm" icon="banknotes" disabled data-test="release-payout-locked">{{ __('Release payment') }}</flux:button>
                                            <span class="text-xs text-zinc-500">{{ __('Unlocks when the renter confirms') }}</span>
                                            @if ($booking->awaitingRenterConfirmation())
                                                <flux:button size="sm" variant="ghost" icon="bell-alert" wire:click="remindRenter({{ $booking->id }})" data-test="remind-renter">{{ __('Remind renter') }}</flux:button>
                                            @endif
                                            <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" wire:click="startRefund({{ $booking->id }})" data-test="refund-renter">{{ __('Refund renter') }}</flux:button>
                                            @break
                                        @case(PayoutStatus::Disputed)
                                            <flux:button size="sm" variant="danger" icon="arrow-uturn-left" wire:click="startRefund({{ $booking->id }})" data-test="refund-renter">{{ __('Refund renter') }}</flux:button>
                                            <flux:button size="sm" variant="ghost" wire:click="startDecline({{ $booking->id }})" data-test="decline-refund">{{ __('Decline request') }}</flux:button>
                                            <span class="text-xs text-zinc-500">{{ __('Release is locked until you decide') }}</span>
                                            @break
                                        @case(PayoutStatus::Refunded)
                                            @if ($booking->refundAwaitingTransfer())
                                                <flux:button size="sm" icon="paper-airplane" wire:click="startSendRefund({{ $booking->id }})" :disabled="$booking->refundAccount() === null" data-test="send-refund">{{ __('Send refund') }}</flux:button>
                                                <span class="text-xs text-zinc-500">{{ __('₱:total to the renter', ['total' => number_format($booking->total)]) }}</span>
                                            @else
                                                <span class="text-xs text-zinc-500">{{ __('Refund sent') }}</span>
                                            @endif
                                            @break
                                        @default
                                            <span class="text-xs text-zinc-500">{{ __('Paid out') }}</span>
                                    @endswitch
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="6" class="py-8 text-center text-zinc-500">{{ __('No payouts here.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        <flux:modal name="refund-renter" class="md:w-md">
            @if ($this->refunding)
                <form wire:submit="refund" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Refund ₱:total to :renter?', ['total' => number_format($this->refunding->total, 2), 'renter' => $this->refunding->renter->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Use this when renter and rental company cannot settle it, such as the wrong vehicle or a broken one. :company is not paid for this booking, and a booking whose car was never handed over is cancelled. Afterwards, send the money to the renter\'s account and press “Send refund” to record the reference.', ['company' => $this->refunding->company->displayName()]) }}</flux:text>
                    </div>
                    <p class="rounded-xl bg-zinc-50 p-4 text-sm text-zinc-700" data-test="refund-destination">
                        @if ($this->refunding->refundAccount())
                            {{ __('The renter wants it sent to :account.', ['account' => $this->refunding->refundAccount()->describe()]) }}
                        @else
                            {{ __('The renter has not said where to send it yet; they will be asked on their trip page.') }}
                        @endif
                    </p>
                    <flux:textarea wire:model="refundReason" :label="__('Reason (both sides see this)')" rows="3" :placeholder="__('e.g. The vehicle handed over was not the one booked.')" data-test="refund-reason" />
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

        <flux:modal name="release-payout" class="md:w-md">
            @if ($this->releasing)
                <form wire:submit="release" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Release ₱:amount to :company?', ['amount' => number_format($this->releasing->subtotal, 2), 'company' => $this->releasing->company->displayName()]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Send the money to the rental company first (GCash, Maya, or bank transfer), then record it here. The company is told it was released.') }}</flux:text>
                    </div>
                    <dl class="space-y-1.5 rounded-xl bg-zinc-50 p-4 text-sm">
                        <div class="flex justify-between gap-4">
                            <dt class="text-zinc-500">{{ __('Booking') }}</dt>
                            <dd class="text-end text-zinc-900">{{ $this->releasing->reference }} &middot; {{ $this->releasing->vehicle->name }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-zinc-500">{{ __('Contact') }}</dt>
                            <dd class="min-w-0 break-all text-end text-zinc-900">{{ collect([$this->releasing->company->phone, $this->releasing->company->email])->filter()->implode(' · ') }}</dd>
                        </div>
                        <div class="flex justify-between gap-4" data-test="release-destination">
                            <dt class="text-zinc-500">{{ __('Send to') }}</dt>
                            <dd class="min-w-0 break-all text-end font-semibold text-zinc-900">
                                {{ $this->releasing->company->payoutAccount()?->describe() ?? __('No payout account yet') }}
                            </dd>
                        </div>
                    </dl>
                    @if ($this->releasing->company->payoutAccount() === null)
                        <flux:callout variant="warning" icon="exclamation-triangle">
                            <flux:callout.text>{{ __(':company has not added a payout account yet. Ask them to add one on their Payouts page; release unlocks once they do.', ['company' => $this->releasing->company->displayName()]) }}</flux:callout.text>
                        </flux:callout>
                    @endif
                    <flux:input wire:model="transferReference" :label="__('Transfer reference')" :placeholder="__('e.g. GCash reference number')" data-test="transfer-reference" />
                    <flux:error name="payout" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" :disabled="$this->releasing->company->payoutAccount() === null" data-test="confirm-release">{{ __('Release payout') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    </x-app.content>
</div>
