<?php

use App\Enums\PayoutStatus;
use App\Livewire\Forms\TransferAccountForm;
use App\Models\Booking;
use App\Support\ActivityLogger;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Payouts')] class extends Component {
    use WithPagination;

    public TransferAccountForm $account;

    public bool $editingAccount = false;

    /**
     * Start from the payout account on file; ask for one straight away if there is none.
     */
    public function mount(): void
    {
        $this->account->fillFromAccount(Auth::user()->payoutAccount());
        $this->editingAccount = Auth::user()->payoutAccount() === null;
    }

    /**
     * Money per payout stage: still held, being sent, and sent.
     *
     * @return array<string, array{count: int, amount: int}>
     */
    #[Computed]
    public function totals(): array
    {
        return collect([PayoutStatus::Held, PayoutStatus::Ready, PayoutStatus::Disputed, PayoutStatus::Released])
            ->mapWithKeys(fn (PayoutStatus $status) => [$status->value => [
                'count' => Auth::user()->companyBookings()->withPayoutStatus($status)->count(),
                'amount' => (int) Auth::user()->companyBookings()->withPayoutStatus($status)->sum('subtotal'),
            ]])
            ->all();
    }

    /**
     * Every paid booking, newest first, with where its payout stands.
     *
     * @return LengthAwarePaginator<int, Booking>
     */
    #[Computed]
    public function bookings(): LengthAwarePaginator
    {
        return Auth::user()->companyBookings()
            ->with(['vehicle', 'renter'])
            ->where(fn ($query) => $query->whereIn('status', Booking::PAID)->orWhereNotNull('payout_released_at')->orWhereNotNull('refunded_at'))
            ->latest('pickup_at')
            ->paginate(15);
    }

    /**
     * Save where CarHub should send the company's payouts.
     */
    public function saveAccount(): void
    {
        $account = $this->account->toAccount();
        $company = Auth::user();

        $company->setPayoutAccount($account);

        ActivityLogger::record('company.payout_account_set', __(':company updated its payout account.', ['company' => $company->displayName()]), $company, ['account' => $account->describe(masked: true)], $company);

        $this->editingAccount = false;

        Flux::toast(variant: 'success', text: __('Payout account saved. CarHub sends your payouts here.'));
    }
}; ?>

<div>
    <x-app.page-header
        :title="__('Payouts')"
        :description="__('How you get paid: CarHub holds each renter\'s payment, then sends your share to your payout account once the renter confirms they have the car.')"
    />

    <x-app.content width="5xl" class="space-y-6">
        @php($payoutAccount = auth()->user()->payoutAccount())

        <flux:card class="space-y-4" data-test="payout-account">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading size="lg">{{ __('Payout account') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('Where CarHub sends your money. Only you and CarHub administrators see it.') }}</flux:text>
                </div>
                @if ($payoutAccount && ! $editingAccount)
                    <flux:button size="sm" icon="pencil-square" wire:click="$set('editingAccount', true)">{{ __('Change') }}</flux:button>
                @endif
            </div>

            @if ($editingAccount)
                @unless ($payoutAccount)
                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.text>{{ __('Add a payout account so CarHub can send you the money from your rentals. Payouts cannot be released until you do.') }}</flux:callout.text>
                    </flux:callout>
                @endunless

                <form wire:submit="saveAccount" class="space-y-4">
                    <x-payments.account-fields :form="$account" model="account" :legend="__('Receive payouts by')" />
                    <div class="flex justify-end gap-2">
                        @if ($payoutAccount)
                            <flux:button variant="ghost" wire:click="$set('editingAccount', false)">{{ __('Cancel') }}</flux:button>
                        @endif
                        <flux:button type="submit" variant="primary" data-test="save-payout-account">{{ __('Save payout account') }}</flux:button>
                    </div>
                </form>
            @else
                <p class="flex items-center gap-2 rounded-lg bg-zinc-50 px-4 py-3 font-medium text-zinc-900 [overflow-wrap:anywhere]" data-test="payout-account-on-file">
                    <flux:icon.banknotes variant="mini" class="size-5 shrink-0 text-emerald-600" />
                    {{ $payoutAccount?->describe() }}
                </p>
            @endif
        </flux:card>

        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <x-dashboard.stat :label="__('Held by CarHub')" :value="'₱'.number_format($this->totals['held']['amount'])" :hint="__('Waiting for renters to confirm they have the car')" />
            <x-dashboard.stat :label="__('Being sent to you')" :value="'₱'.number_format($this->totals['ready']['amount'])" :hint="__('Renter confirmed; CarHub is sending it')" :tone="$this->totals['ready']['count'] > 0 ? 'attention' : 'default'" />
            <x-dashboard.stat :label="__('On hold for a refund request')" :value="'₱'.number_format($this->totals['disputed']['amount'])" :hint="__('Answer the request on the booking')" />
            <x-dashboard.stat :label="__('Sent to you')" :value="'₱'.number_format($this->totals['released']['amount'])" :hint="trans_choice('{0} No payouts yet|{1} :count payout|[2,*] :count payouts', $this->totals['released']['count'], ['count' => $this->totals['released']['count']])" />
        </div>

        <flux:card class="space-y-3">
            <flux:heading>{{ __('How cash-out works') }}</flux:heading>
            <ol class="space-y-2 text-sm text-zinc-700">
                @foreach ([
                    __('The renter pays CarHub when they book. CarHub holds the money so neither side can be cheated.'),
                    __('You hand over the car. The renter confirms in CarHub that they have it; from then on they can no longer ask for a refund.'),
                    __('CarHub sends your share (the rent, without CarHub\'s service fee) to your payout account and records the transfer reference.'),
                    __('You are notified with the amount, the account it went to, and the reference, so you can match it in your GCash, Maya or bank history.'),
                ] as $step)
                    <li class="flex gap-3">
                        <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-bold text-brand-700">{{ $loop->iteration }}</span>
                        <span>{{ $step }}</span>
                    </li>
                @endforeach
            </ol>
        </flux:card>

        <flux:card class="space-y-4">
            <flux:heading>{{ __('Your payouts') }}</flux:heading>

            @if ($this->bookings->isEmpty())
                <flux:text>{{ __('No paid bookings yet. Payouts show here once renters pay.') }}</flux:text>
            @else
                <flux:table :paginate="$this->bookings">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Booking') }}</flux:table.column>
                        <flux:table.column>{{ __('Renter') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Your share') }}</flux:table.column>
                        <flux:table.column>{{ __('Payout') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->bookings as $booking)
                            @php($payout = $booking->payoutStatus())
                            <flux:table.row :key="$booking->id">
                                <flux:table.cell>
                                    <a href="{{ route('company.bookings.show', $booking) }}" class="font-medium text-zinc-900 hover:underline" wire:navigate>{{ $booking->vehicle->name }}</a>
                                    <div class="text-xs text-zinc-500">{{ $booking->reference }} &middot; {{ $booking->pickup_at->format('M j, Y') }}</div>
                                </flux:table.cell>
                                <flux:table.cell>{{ $booking->renter->name }}</flux:table.cell>
                                <flux:table.cell align="end" class="font-medium tabular-nums text-zinc-900">&#8369;{{ number_format($booking->subtotal) }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($payout)
                                        <flux:badge size="sm" :color="$payout->color()">{{ $payout->label() }}</flux:badge>
                                    @endif
                                    @if ($booking->payout_released_at)
                                        <div class="mt-1 max-w-64 whitespace-normal text-xs text-zinc-600 [overflow-wrap:anywhere]" data-test="payout-sent-details">
                                            {{ __('Sent :date to :account', ['date' => $booking->payout_released_at->format('M j, Y'), 'account' => $booking->payout_destination ?? __('your payout account')]) }}
                                            @if ($booking->payout_reference)
                                                &middot; {{ __('Ref. :reference', ['reference' => $booking->payout_reference]) }}
                                            @endif
                                        </div>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    </x-app.content>
</div>
