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
                fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereIn('status', Booking::PAID)->orWhereNotNull('payout_released_at')),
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
            ->with(['vehicle', 'renter', 'company'])
            ->orderByRaw('case when payout_released_at is null and renter_confirmed_pickup_at is not null then 0 else 1 end')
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
            'amount' => (int) Booking::withPayoutStatus($status)->sum('subtotal'),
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
        $this->validate(['transferReference' => ['nullable', 'string', 'max:100']]);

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
        :description="__('CarHub holds each rental company’s share until the renter confirms they have the vehicle. Send the money, then release it here.')"
    />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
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
                                    <div class="mt-1 text-xs text-zinc-500">{{ $booking->payout_released_at->format('M j, Y') }}@if ($booking->payout_reference) &middot; {{ $booking->payout_reference }}@endif</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($payout === PayoutStatus::Ready)
                                    <flux:button size="sm" variant="primary" icon="banknotes" wire:click="startRelease({{ $booking->id }})" data-test="release-payout">{{ __('Release payment') }}</flux:button>
                                @elseif ($payout === PayoutStatus::Held)
                                    <div class="flex flex-col items-end gap-1.5">
                                        <flux:button size="sm" icon="banknotes" disabled data-test="release-payout-locked">{{ __('Release payment') }}</flux:button>
                                        <span class="text-xs text-zinc-500">{{ __('Unlocks when the renter confirms') }}</span>
                                        @if ($booking->awaitingRenterConfirmation())
                                            <flux:button size="sm" variant="ghost" icon="bell-alert" wire:click="remindRenter({{ $booking->id }})" data-test="remind-renter">{{ __('Remind renter') }}</flux:button>
                                        @endif
                                    </div>
                                @else
                                    <span class="text-xs text-zinc-500">{{ __('Paid out') }}</span>
                                @endif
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
                    </dl>
                    <flux:input wire:model="transferReference" :label="__('Transfer reference (optional)')" :placeholder="__('e.g. GCash reference number')" />
                    <flux:error name="payout" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="confirm-release">{{ __('Release payout') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    </x-app.content>
</div>
