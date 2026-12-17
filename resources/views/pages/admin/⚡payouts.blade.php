<?php

use App\Actions\Bookings\RemindRenterToConfirmPickup;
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
        :description="__('CarHub holds each rental company’s share until the renter confirms they have the vehicle. Send the money, then release it here. Refund requests are handled on the Refunds page.')"
    />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <x-dashboard.stat
                :label="__('Refund requested')"
                :value="number_format($this->totals['disputed']['count'])"
                :hint="'₱'.number_format($this->totals['disputed']['amount']).' '.__('— refund or decline')"
                :href="route('admin.refunds')"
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
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-500">{{ $booking->payout_released_at->format('M j, Y') }}@if ($booking->payout_destination) &middot; {{ $booking->payout_destination }}@endif @if ($booking->payout_reference) &middot; {{ __('Ref. :reference', ['reference' => $booking->payout_reference]) }}@endif</div>
                                @elseif ($booking->refunded_at)
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-500">{{ $booking->refunded_at->format('M j, Y') }} &middot; {{ $booking->refund_reason }}</div>
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-700" data-test="refund-account">
                                        @if ($booking->refund_sent_at)
                                            {{ __('Sent :date to :account · Ref. :reference', ['date' => $booking->refund_sent_at->format('M j, Y'), 'account' => $booking->refundAccount()?->describe(), 'reference' => $booking->refund_reference]) }}
                                        @elseif ($booking->refundAccount())
                                            {{ __('Send to :account', ['account' => $booking->refundAccount()->describe()]) }}
                                        @else
                                            <span class="text-amber-700">{{ __('Waiting for the renter to say where to send it.') }}</span>
                                        @endif
                                    </div>
                                @elseif ($payout === PayoutStatus::Disputed)
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-orange-700" data-test="refund-request-reason">“{{ $booking->refund_request_reason }}”</div>
                                    @if ($booking->refundAccount())
                                        <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-700" data-test="refund-account">{{ __('Refund to: :account', ['account' => $booking->refundAccount()->describe()]) }}</div>
                                    @endif
                                    @if ($booking->refund_company_response)
                                        <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-700" data-test="refund-company-response">{{ __('Company: “:response”', ['response' => $booking->refund_company_response]) }}</div>
                                    @else
                                        <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-500">{{ __('The rental company has not answered yet.') }}</div>
                                    @endif
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-500" data-test="dispute-evidence">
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
                                            <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" :href="route('admin.refunds', ['refund' => $booking->reference])" wire:navigate data-test="refund-renter">{{ __('Refund renter') }}</flux:button>
                                            @break
                                        @case(PayoutStatus::Disputed)
                                            <flux:button size="sm" variant="primary" icon="arrow-uturn-left" :href="route('admin.refunds', ['search' => $booking->reference])" wire:navigate data-test="open-refund">{{ __('Decide in Refunds') }}</flux:button>
                                            <span class="text-xs text-zinc-500">{{ __('Release is locked until you decide') }}</span>
                                            @break
                                        @case(PayoutStatus::Refunded)
                                            @if ($booking->refundAwaitingTransfer())
                                                <flux:button size="sm" icon="paper-airplane" :href="route('admin.refunds', ['tab' => 'send', 'search' => $booking->reference])" wire:navigate data-test="open-refund">{{ __('Send in Refunds') }}</flux:button>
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
