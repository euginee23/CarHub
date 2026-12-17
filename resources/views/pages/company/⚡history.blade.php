<?php

use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('History')] class extends Component {
    use WithPagination;

    /**
     * "booked", "returned", or "payments".
     */
    #[Url(except: 'booked')]
    public string $tab = 'booked';

    #[Url(except: '')]
    public string $search = '';

    /**
     * The tabs, with how many entries each holds.
     *
     * @return array<string, array{label: string, count: int}>
     */
    #[Computed]
    public function tabs(): array
    {
        return [
            'booked' => ['label' => __('Booked'), 'count' => $this->company()->companyBookings()->count()],
            'returned' => ['label' => __('Returned'), 'count' => $this->company()->companyBookings()->whereNotNull('returned_at')->count()],
            'payments' => ['label' => __('Payments'), 'count' => $this->companyPayments()->count()],
        ];
    }

    /**
     * Headline totals across the company's whole history.
     *
     * @return array{earned: int, released: int}
     */
    #[Computed]
    public function totals(): array
    {
        return [
            'earned' => (int) $this->company()->companyBookings()->whereIn('status', Booking::PAID)->whereNull('refunded_at')->sum('subtotal'),
            'released' => (int) $this->company()->companyBookings()->withPayoutStatus(PayoutStatus::Released)->sum('subtotal'),
        ];
    }

    /**
     * Every booking made on the company's vehicles, newest first.
     *
     * @return LengthAwarePaginator<int, Booking>
     */
    #[Computed]
    public function booked(): LengthAwarePaginator
    {
        return $this->searchBookings($this->company()->companyBookings()->getQuery())
            ->with(['vehicle', 'renter'])
            ->latest()
            ->latest('id')
            ->paginate(15, pageName: 'booked-page');
    }

    /**
     * Every rental that came back, most recent return first.
     *
     * @return LengthAwarePaginator<int, Booking>
     */
    #[Computed]
    public function returned(): LengthAwarePaginator
    {
        return $this->searchBookings($this->company()->companyBookings()->getQuery())
            ->with(['vehicle', 'renter'])
            ->whereNotNull('returned_at')
            ->latest('returned_at')
            ->paginate(15, pageName: 'returned-page');
    }

    /**
     * Every payment renters made for the company's vehicles, newest first.
     *
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return $this->companyPayments()
            ->with(['booking.vehicle', 'booking.renter'])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'like', '%'.$search.'%')
                ->orWhereIn('booking_id', $this->searchBookings($this->company()->companyBookings()->getQuery())->select('id'))))
            ->latest('paid_at')
            ->latest('id')
            ->paginate(15, pageName: 'payments-page');
    }

    /**
     * Payments that brought money in for the company's bookings.
     *
     * @return Builder<Payment>
     */
    protected function companyPayments(): Builder
    {
        return Payment::query()
            ->whereIn('booking_id', $this->company()->companyBookings()->select('id'))
            ->whereIn('status', [PaymentStatus::Paid, PaymentStatus::RefundDue, PaymentStatus::Refunded]);
    }

    /**
     * Narrow bookings to those matching the search: a reference, renter, or vehicle.
     *
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    protected function searchBookings(Builder $query): Builder
    {
        $search = trim($this->search);

        if ($search === '') {
            return $query;
        }

        return $query->where(fn (Builder $query) => $query
            ->where('reference', 'like', '%'.$search.'%')
            ->orWhereIn('renter_id', User::query()->where('name', 'like', '%'.$search.'%')->select('id'))
            ->orWhereIn('vehicle_id', $this->company()->vehicles()
                ->where(fn (Builder $query) => $query->where('brand', 'like', '%'.$search.'%')->orWhere('model', 'like', '%'.$search.'%')->orWhere('plate_number', 'like', '%'.$search.'%'))
                ->select('id')));
    }

    /**
     * Go back to the first page whenever the tab or search changes.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'search'], true)) {
            $this->resetPage('booked-page');
            $this->resetPage('returned-page');
            $this->resetPage('payments-page');
        }
    }

    /**
     * The signed-in rental company.
     */
    protected function company(): User
    {
        /** @var User */
        return Auth::user();
    }
}; ?>

<div>
    <x-app.page-header :title="__('History')" :description="__('Everyone who booked your vehicles, every car that came back, and every payment, in one place.')" />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <x-dashboard.stat :label="__('Bookings')" :value="number_format($this->tabs['booked']['count'])" :hint="__('Every request ever made')" />
            <x-dashboard.stat :label="__('Returned')" :value="number_format($this->tabs['returned']['count'])" :hint="__('Cars brought back')" />
            <x-dashboard.stat :label="__('Earned')" :value="'₱'.number_format($this->totals['earned'])" :hint="__('Your share of paid rentals')" />
            <x-dashboard.stat :label="__('Sent to you')" :value="'₱'.number_format($this->totals['released'])" :hint="__('Payouts CarHub released')" />
        </div>

        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex flex-wrap gap-2">
                @foreach ($this->tabs as $key => $option)
                    <flux:button wire:key="tab-{{ $key }}" size="sm" :variant="$tab === $key ? 'primary' : 'outline'" wire:click="$set('tab', '{{ $key }}')" data-test="history-tab-{{ $key }}">
                        {{ $option['label'] }}
                        <flux:badge size="sm" color="zinc" class="ms-1">{{ $option['count'] }}</flux:badge>
                    </flux:button>
                @endforeach
            </div>
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search renter, vehicle, or reference')" clearable class="sm:max-w-xs" />
        </div>

        @if ($tab === 'returned')
            @if ($this->returned->isEmpty())
                <flux:card class="text-center"><flux:text>{{ __('No vehicles have been returned yet.') }}</flux:text></flux:card>
            @else
                {{-- Phones: one card per return. --}}
                <div class="space-y-3 sm:hidden">
                    @foreach ($this->returned as $booking)
                        @php($late = $booking->returned_at->greaterThan($booking->return_at))
                        <a wire:key="returned-card-{{ $booking->id }}" href="{{ route('company.bookings.show', $booking) }}" wire:navigate class="block rounded-2xl border border-zinc-200 bg-white p-4" data-test="returned-card">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-zinc-900">{{ $booking->vehicle->name }}</p>
                                    <p class="text-sm text-zinc-600">{{ $booking->renter->name }}</p>
                                </div>
                                <flux:badge size="sm" :color="$late ? 'amber' : 'green'" class="shrink-0">{{ $late ? __('Late') : __('On time') }}</flux:badge>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
                                <div><dt class="text-zinc-500">{{ __('Returned') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->returned_at->format('M j, g:i A') }}</dd></div>
                                <div><dt class="text-zinc-500">{{ __('Was due') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->return_at->format('M j, g:i A') }}</dd></div>
                                <div><dt class="text-zinc-500">{{ __('Odometer') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->return_odometer !== null ? number_format($booking->return_odometer).' km' : '—' }}</dd></div>
                                <div><dt class="text-zinc-500">{{ __('Fuel') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->return_fuel?->label() ?? '—' }}</dd></div>
                            </dl>
                            <p class="mt-2 text-xs text-zinc-500">{{ $booking->reference }}</p>
                        </a>
                    @endforeach
                </div>

                {{-- Tablets and up: the full table. --}}
                <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:block sm:px-6">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Returned') }}</flux:table.column>
                            <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                            <flux:table.column>{{ __('Renter') }}</flux:table.column>
                            <flux:table.column>{{ __('Picked up') }}</flux:table.column>
                            <flux:table.column>{{ __('Condition') }}</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->returned as $booking)
                                @php($late = $booking->returned_at->greaterThan($booking->return_at))
                                <flux:table.row :key="'returned-'.$booking->id" data-test="returned-row">
                                    <flux:table.cell>
                                        <div class="text-zinc-900">{{ $booking->returned_at->format('M j, Y g:i A') }}</div>
                                        <div @class(['text-xs', 'text-amber-700' => $late, 'text-zinc-500' => ! $late])>
                                            {{ $late ? __('Late · due :due', ['due' => $booking->return_at->format('M j, g:i A')]) : __('On time') }}
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <div class="font-medium text-zinc-900">{{ $booking->vehicle->name }}</div>
                                        <div class="text-xs text-zinc-500">{{ $booking->reference }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $booking->renter->name }}</flux:table.cell>
                                    <flux:table.cell class="text-zinc-600">{{ $booking->picked_up_at?->format('M j, g:i A') ?? '—' }}</flux:table.cell>
                                    <flux:table.cell class="text-zinc-600">
                                        @if ($booking->return_odometer !== null)
                                            <div>{{ number_format($booking->return_odometer) }} km</div>
                                        @endif
                                        @if ($booking->return_fuel)
                                            <div class="text-xs text-zinc-500">{{ __('Fuel: :level', ['level' => $booking->return_fuel->label()]) }}</div>
                                        @endif
                                        @if ($booking->return_odometer === null && ! $booking->return_fuel)
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" :href="route('company.bookings.show', $booking)" wire:navigate>{{ __('View') }}</flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$this->returned" />
            @endif
        @elseif ($tab === 'payments')
            @if ($this->payments->isEmpty())
                <flux:card class="text-center"><flux:text>{{ __('No payments yet.') }}</flux:text></flux:card>
            @else
                {{-- Phones: one card per payment. --}}
                <div class="space-y-3 sm:hidden">
                    @foreach ($this->payments as $payment)
                        @php($booking = $payment->booking)
                        @php($payout = $booking->payoutStatus())
                        <a wire:key="payment-card-{{ $payment->id }}" href="{{ route('company.bookings.show', $booking) }}" wire:navigate class="block rounded-2xl border border-zinc-200 bg-white p-4" data-test="company-payment-card">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-zinc-900">{{ $booking->vehicle->name }}</p>
                                    <p class="text-sm text-zinc-600">{{ $booking->renter->name }}</p>
                                </div>
                                <div class="shrink-0 text-end">
                                    <p class="font-bold tabular-nums text-zinc-900">&#8369;{{ number_format($booking->subtotal, 2) }}</p>
                                    <p class="text-xs text-zinc-500">{{ __('your share') }}</p>
                                </div>
                            </div>
                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                @if ($payout)
                                    <flux:badge size="sm" :color="$payout->color()">{{ $payout->label() }}</flux:badge>
                                @else
                                    <flux:badge size="sm" :color="$payment->status->color()">{{ $payment->status->label() }}</flux:badge>
                                @endif
                                <span class="text-xs text-zinc-500">{{ __('Renter paid ₱:amount by :method', ['amount' => number_format($payment->amountInPesos(), 2), 'method' => $payment->methodLabel()]) }}</span>
                            </div>
                            <p class="mt-2 text-xs text-zinc-500">
                                {{ ($payment->paid_at ?? $payment->created_at)?->format('M j, Y · g:i A') }} &middot; {{ $booking->reference }}
                            </p>
                            @if ($booking->payout_released_at)
                                <p class="mt-1 break-all text-xs text-emerald-700">{{ __('Sent :date', ['date' => $booking->payout_released_at->format('M j, Y')]) }}@if ($booking->payout_reference) &middot; {{ $booking->payout_reference }}@endif</p>
                            @endif
                        </a>
                    @endforeach
                </div>

                {{-- Tablets and up: the full table. --}}
                <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:block sm:px-6">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Paid') }}</flux:table.column>
                            <flux:table.column>{{ __('Booking') }}</flux:table.column>
                            <flux:table.column>{{ __('Method') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Renter paid') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Your share') }}</flux:table.column>
                            <flux:table.column>{{ __('Payout') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->payments as $payment)
                                @php($booking = $payment->booking)
                                @php($payout = $booking->payoutStatus())
                                <flux:table.row :key="'payment-'.$payment->id" data-test="company-payment-row">
                                    <flux:table.cell>
                                        <div class="text-zinc-900">{{ ($payment->paid_at ?? $payment->created_at)?->format('M j, Y') }}</div>
                                        <div class="text-xs text-zinc-500">{{ ($payment->paid_at ?? $payment->created_at)?->format('g:i A') }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <a href="{{ route('company.bookings.show', $booking) }}" wire:navigate class="font-medium text-zinc-900 hover:text-brand-700">{{ $booking->vehicle->name }}</a>
                                        <div class="text-xs text-zinc-500">{{ $booking->renter->name }} &middot; {{ $booking->reference }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell class="text-zinc-600">{{ $payment->methodLabel() }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular-nums text-zinc-600">&#8369;{{ number_format($payment->amountInPesos(), 2) }}</flux:table.cell>
                                    <flux:table.cell align="end" class="font-medium tabular-nums text-zinc-900">&#8369;{{ number_format($booking->subtotal, 2) }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($payout)
                                            <flux:badge size="sm" :color="$payout->color()">{{ $payout->label() }}</flux:badge>
                                        @else
                                            <flux:badge size="sm" :color="$payment->status->color()">{{ $payment->status->label() }}</flux:badge>
                                        @endif
                                        @if ($booking->payout_released_at)
                                            <div class="mt-1 text-xs text-zinc-500">{{ __('Sent :date', ['date' => $booking->payout_released_at->format('M j, Y')]) }}@if ($booking->payout_reference) &middot; <span class="font-mono">{{ $booking->payout_reference }}</span>@endif</div>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$this->payments" />
            @endif
        @else
            @if ($this->booked->isEmpty())
                <flux:card class="text-center"><flux:text>{{ __('No one has booked your vehicles yet.') }}</flux:text></flux:card>
            @else
                {{-- Phones: one card per booking. --}}
                <div class="space-y-3 sm:hidden">
                    @foreach ($this->booked as $booking)
                        <a wire:key="booked-card-{{ $booking->id }}" href="{{ route('company.bookings.show', $booking) }}" wire:navigate class="block rounded-2xl border border-zinc-200 bg-white p-4" data-test="booked-card">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-zinc-900">{{ $booking->renter->name }}</p>
                                    <p class="truncate text-sm text-zinc-600">{{ $booking->vehicle->name }}</p>
                                </div>
                                <p class="shrink-0 font-bold tabular-nums text-zinc-900">&#8369;{{ number_format($booking->total) }}</p>
                            </div>
                            <div class="mt-3">
                                <flux:badge size="sm" :color="$booking->status->color()">{{ $booking->status->label() }}</flux:badge>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
                                <div><dt class="text-zinc-500">{{ __('Booked on') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->created_at?->format('M j, Y') }}</dd></div>
                                <div><dt class="text-zinc-500">{{ __('Trip') }}</dt><dd class="font-medium text-zinc-900">{{ $booking->pickup_at->format('M j') }} &ndash; {{ $booking->return_at->format('M j') }}</dd></div>
                            </dl>
                            <p class="mt-2 text-xs text-zinc-500">{{ $booking->reference }}</p>
                        </a>
                    @endforeach
                </div>

                {{-- Tablets and up: the full table. --}}
                <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:block sm:px-6">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Booked on') }}</flux:table.column>
                            <flux:table.column>{{ __('Renter') }}</flux:table.column>
                            <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                            <flux:table.column>{{ __('Trip') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->booked as $booking)
                                <flux:table.row :key="'booked-'.$booking->id" data-test="booked-row">
                                    <flux:table.cell>
                                        <div class="text-zinc-900">{{ $booking->created_at?->format('M j, Y') }}</div>
                                        <div class="text-xs text-zinc-500">{{ $booking->reference }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $booking->renter->name }}</flux:table.cell>
                                    <flux:table.cell class="font-medium text-zinc-900">{{ $booking->vehicle->name }}</flux:table.cell>
                                    <flux:table.cell class="text-zinc-600">{{ $booking->pickup_at->format('M j') }} &ndash; {{ $booking->return_at->format('M j, Y') }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular-nums">&#8369;{{ number_format($booking->total) }}</flux:table.cell>
                                    <flux:table.cell><flux:badge size="sm" :color="$booking->status->color()">{{ $booking->status->label() }}</flux:badge></flux:table.cell>
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" :href="route('company.bookings.show', $booking)" wire:navigate>{{ __('View') }}</flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                <flux:pagination :paginator="$this->booked" />
            @endif
        @endif
    </x-app.content>
</div>
