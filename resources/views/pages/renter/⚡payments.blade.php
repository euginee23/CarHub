<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Payment history')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $search = '';

    /**
     * The renter's payments, before filtering.
     *
     * @return Builder<Payment>
     */
    protected function ownPayments(): Builder
    {
        return Payment::query()->whereIn('booking_id', Auth::user()->bookings()->select('id'));
    }

    /**
     * Every payment the renter has made or started, newest first.
     *
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return $this->ownPayments()
            ->with('booking.vehicle')
            ->when(PaymentStatus::tryFrom($this->status), fn (Builder $query, PaymentStatus $status) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'like', '%'.$search.'%')
                ->orWhere('payer_reference', 'like', '%'.$search.'%')
                ->orWhereIn('booking_id', Auth::user()->bookings()->where('reference', 'like', '%'.$search.'%')->select('id'))))
            ->latest()
            ->latest('id')
            ->paginate(15);
    }

    /**
     * What the renter has paid, and what came back.
     *
     * @return array{paid: float, paidCount: int, refunded: float, pending: int}
     */
    #[Computed]
    public function totals(): array
    {
        $settled = [PaymentStatus::Paid, PaymentStatus::RefundDue, PaymentStatus::Refunded];

        return [
            'paid' => (int) $this->ownPayments()->whereIn('status', $settled)->sum('amount') / 100,
            'paidCount' => $this->ownPayments()->whereIn('status', $settled)->count(),
            'refunded' => (int) $this->ownPayments()->whereIn('status', [PaymentStatus::RefundDue, PaymentStatus::Refunded])->sum('amount') / 100,
            'pending' => $this->ownPayments()->where('status', PaymentStatus::Pending)->count(),
        ];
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
}; ?>

<div>
    <x-app.page-header :title="__('Payment history')" :description="__('Every payment you have made on CarHub, with its receipt reference and what happened to it.')" />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-3">
            <x-dashboard.stat :label="__('Total paid')" :value="'₱'.number_format($this->totals['paid'], 2)" :hint="trans_choice('{0} No payments yet|{1} :count payment|[2,*] :count payments', $this->totals['paidCount'], ['count' => $this->totals['paidCount']])" />
            <x-dashboard.stat :label="__('Refunded to you')" :value="'₱'.number_format($this->totals['refunded'], 2)" :hint="__('Refunds sent or being sent')" />
            <x-dashboard.stat :label="__('Waiting')" :value="number_format($this->totals['pending'])" :hint="__('Payments not finished or being checked')" class="col-span-2 lg:col-span-1" />
        </div>

        <div class="grid gap-4 sm:grid-cols-[1fr_12rem]">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search a reference')" clearable />
            <flux:select wire:model.live="status">
                <flux:select.option value="">{{ __('Any status') }}</flux:select.option>
                @foreach (PaymentStatus::cases() as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        @if ($this->payments->isEmpty())
            <flux:card class="text-center">
                <flux:heading>{{ __('No payments yet') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Payments appear here once you pay for a booking.') }}</flux:text>
            </flux:card>
        @else
            {{-- Phones: one card per payment, with nothing hidden off to the side. --}}
            <div class="space-y-3 sm:hidden" data-test="payment-cards">
                @foreach ($this->payments as $payment)
                    <a wire:key="payment-card-{{ $payment->id }}" href="{{ route('trips.show', $payment->booking) }}" wire:navigate class="block rounded-2xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-300" data-test="payment-card">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate font-semibold text-zinc-900">{{ $payment->booking->vehicle->name }}</p>
                                <p class="text-xs text-zinc-500">{{ ($payment->paid_at ?? $payment->created_at)?->format('M j, Y · g:i A') }}</p>
                            </div>
                            <p class="shrink-0 font-bold tabular-nums text-zinc-900">&#8369;{{ number_format($payment->amountInPesos(), 2) }}</p>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <flux:badge size="sm" :color="$payment->status->color()">{{ $payment->isAwaitingReview() ? __('Being checked by CarHub') : $payment->status->label() }}</flux:badge>
                            @if ($payment->method)
                                <span class="text-xs text-zinc-500">{{ $payment->methodLabel() }}</span>
                            @endif
                        </div>
                        <dl class="mt-3 space-y-0.5 text-xs text-zinc-500">
                            <div class="flex gap-1.5"><dt>{{ __('Booking') }}</dt><dd class="min-w-0 break-all font-medium text-zinc-700">{{ $payment->booking->reference }}</dd></div>
                            <div class="flex gap-1.5"><dt>{{ __('Payment') }}</dt><dd class="min-w-0 break-all font-medium text-zinc-700">{{ $payment->reference }}</dd></div>
                            @if ($payment->payer_reference)
                                <div class="flex gap-1.5"><dt>{{ __('Receipt') }}</dt><dd class="min-w-0 break-all font-medium text-zinc-700">{{ $payment->payer_reference }}</dd></div>
                            @endif
                        </dl>
                        @if ($payment->failure_reason && $payment->status !== PaymentStatus::Paid)
                            <p class="mt-2 text-xs text-zinc-500">{{ $payment->failure_reason }}</p>
                        @endif
                    </a>
                @endforeach
            </div>

            {{-- Tablets and up: the full table. --}}
            <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:block sm:px-6">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Date') }}</flux:table.column>
                        <flux:table.column>{{ __('Booking') }}</flux:table.column>
                        <flux:table.column>{{ __('Method') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->payments as $payment)
                            <flux:table.row :key="$payment->id" data-test="payment-row">
                                <flux:table.cell>
                                    <div class="text-zinc-900">{{ ($payment->paid_at ?? $payment->created_at)?->format('M j, Y') }}</div>
                                    <div class="text-xs text-zinc-500">{{ ($payment->paid_at ?? $payment->created_at)?->format('g:i A') }}</div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <a href="{{ route('trips.show', $payment->booking) }}" wire:navigate class="font-medium text-zinc-900 hover:text-brand-700">{{ $payment->booking->vehicle->name }}</a>
                                    <div class="text-xs text-zinc-500">{{ $payment->booking->reference }} &middot; {{ $payment->reference }}</div>
                                </flux:table.cell>
                                <flux:table.cell class="text-zinc-600">
                                    {{ $payment->methodLabel() }}
                                    @if ($payment->payer_reference)
                                        <div class="text-xs text-zinc-500">{{ __('Receipt :receipt', ['receipt' => $payment->payer_reference]) }}</div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end" class="font-medium text-zinc-900 tabular-nums">&#8369;{{ number_format($payment->amountInPesos(), 2) }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$payment->status->color()">{{ $payment->isAwaitingReview() ? __('Being checked by CarHub') : $payment->status->label() }}</flux:badge>
                                    @if ($payment->failure_reason && $payment->status !== PaymentStatus::Paid)
                                        <div class="mt-1 max-w-56 whitespace-normal text-xs text-zinc-500">{{ $payment->failure_reason }}</div>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>

            <flux:pagination :paginator="$this->payments" />
        @endif
    </x-app.content>
</div>
