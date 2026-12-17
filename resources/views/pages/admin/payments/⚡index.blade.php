<?php

use App\Actions\Payments\ApproveManualPayment;
use App\Actions\Payments\MarkPaymentRefunded;
use App\Actions\Payments\RejectManualPayment;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Payments')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $method = '';

    #[Url(except: '')]
    public string $search = '';

    public ?int $approvingPaymentId = null;

    public ?int $rejectingPaymentId = null;

    public string $rejectReason = '';

    /**
     * The payments matching the filters, applied to a fresh query.
     *
     * @return Builder<Payment>
     */
    protected function filtered(): Builder
    {
        return Payment::query()
            ->when(PaymentStatus::tryFrom($this->status), fn (Builder $query, PaymentStatus $status) => $query->where('status', $status))
            ->when(PaymentMethod::tryFrom($this->method), fn (Builder $query, PaymentMethod $method) => $query->where('method', $method))
            ->when(filled($this->search), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'like', '%'.trim($this->search).'%')
                ->orWhereHas('booking', fn (Builder $query) => $query->where('reference', 'like', '%'.trim($this->search).'%'))));
    }

    /**
     * Every payment attempt matching the filters, newest first.
     *
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        return $this->filtered()->with('booking.renter')->latest()->paginate(20);
    }

    /**
     * Totals for the filtered payments.
     *
     * @return array{count: int, collected: float, refundDue: int}
     */
    #[Computed]
    public function totals(): array
    {
        return [
            'count' => $this->filtered()->count(),
            'collected' => (int) $this->filtered()->where('status', PaymentStatus::Paid)->sum('amount') / 100,
            'refundDue' => Payment::where('status', PaymentStatus::RefundDue)->count(),
        ];
    }

    /**
     * QR payments renters sent that no administrator has checked yet, oldest first.
     *
     * @return Collection<int, Payment>
     */
    #[Computed]
    public function toCheck(): Collection
    {
        return Payment::awaitingReview()->with(['booking.renter', 'booking.vehicle'])->oldest('id')->get();
    }

    /**
     * Receipt reference numbers sent on more than one payment, which may be a reused receipt.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function reusedReceipts(): array
    {
        $references = $this->toCheck->pluck('payer_reference')->filter()->all();

        return Payment::whereIn('payer_reference', $references)
            ->groupBy('payer_reference')
            ->havingRaw('count(*) > 1')
            ->pluck('payer_reference')
            ->all();
    }

    /**
     * The payment the administrator is about to confirm.
     */
    #[Computed]
    public function approving(): ?Payment
    {
        return $this->approvingPaymentId === null ? null : Payment::with('booking.renter')->find($this->approvingPaymentId);
    }

    /**
     * The payment the administrator is about to reject.
     */
    #[Computed]
    public function rejecting(): ?Payment
    {
        return $this->rejectingPaymentId === null ? null : Payment::with('booking.renter')->find($this->rejectingPaymentId);
    }

    /**
     * Ask the administrator to confirm they found the money.
     */
    public function startApprove(int $paymentId): void
    {
        $this->approvingPaymentId = $paymentId;
        $this->resetErrorBag();
        unset($this->approving);

        Flux::modal('approve-payment')->show();
    }

    /**
     * The money arrived: confirm the booking.
     */
    public function approvePayment(ApproveManualPayment $approveManualPayment): void
    {
        $payment = $approveManualPayment->handle(Payment::findOrFail($this->approvingPaymentId), Auth::user());

        $this->reset('approvingPaymentId');
        unset($this->toCheck, $this->payments, $this->totals, $this->approving);

        Flux::modal('approve-payment')->close();
        Flux::toast(variant: 'success', text: $payment->status === PaymentStatus::Paid
            ? __('Payment confirmed. Booking :reference is booked, and the renter and rental company were told.', ['reference' => $payment->booking->reference])
            : __('Payment recorded, but booking :reference had already closed, so the renter must be refunded.', ['reference' => $payment->booking->reference]));
    }

    /**
     * Ask why the payment could not be found.
     */
    public function startReject(int $paymentId): void
    {
        $this->rejectingPaymentId = $paymentId;
        $this->rejectReason = '';
        $this->resetErrorBag();
        unset($this->rejecting);

        Flux::modal('reject-payment')->show();
    }

    /**
     * The money was not found: tell the renter why, so they can pay or send their receipt again.
     */
    public function rejectPayment(RejectManualPayment $rejectManualPayment): void
    {
        $this->validate(
            ['rejectReason' => ['required', 'string', 'min:5', 'max:500']],
            ['rejectReason.required' => __('Tell the renter why, e.g. no ₱18,400 arrived with that reference number.')],
            ['rejectReason' => __('reason')],
        );

        $rejectManualPayment->handle(Payment::findOrFail($this->rejectingPaymentId), Auth::user(), $this->rejectReason);

        $this->reset(['rejectingPaymentId', 'rejectReason']);
        unset($this->toCheck, $this->payments, $this->totals, $this->rejecting);

        Flux::modal('reject-payment')->close();
        Flux::toast(text: __('Payment rejected. The renter was told why and can send it again.'));
    }

    /**
     * Go back to the first page whenever the filters change.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'method', 'search'], true)) {
            $this->resetPage();
        }
    }

    /**
     * Record that a refund was issued.
     */
    public function markRefunded(int $paymentId, MarkPaymentRefunded $markPaymentRefunded): void
    {
        $markPaymentRefunded->handle(Payment::findOrFail($paymentId), Auth::user());

        unset($this->payments, $this->totals);

        Flux::toast(variant: 'success', text: __('Payment marked as refunded.'));
    }
}; ?>

<div>
    <x-app.page-header :title="__('Payments')" :description="__('Every payment attempt on CarHub, with what was collected and what is owed back.')" />

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-dashboard.stat :label="__('Payments shown')" :value="number_format($this->totals['count'])" />
            <x-dashboard.stat :label="__('Collected (paid)')" :value="'₱'.number_format($this->totals['collected'], 2)" />
            <x-dashboard.stat
                :label="__('Refunds due')"
                :value="number_format($this->totals['refundDue'])"
                :tone="$this->totals['refundDue'] > 0 ? 'attention' : 'default'"
                :hint="__('Issue in the PayMongo dashboard, then mark refunded here.')"
            />
        </div>

        @if ($this->toCheck->isNotEmpty())
            <section class="space-y-3" data-test="payments-to-check">
                <div>
                    <flux:heading size="lg">{{ __('Payments to check (:count)', ['count' => $this->toCheck->count()]) }}</flux:heading>
                    <flux:text>{{ __('Renters paid by scanning your QR. CarHub cannot see that money: find each amount and reference number in your account, then confirm it, or reject it if it never arrived.') }}</flux:text>
                </div>

                @foreach ($this->toCheck as $pending)
                    <flux:card wire:key="to-check-{{ $pending->id }}" class="flex flex-col gap-4 sm:flex-row sm:items-start" data-test="payment-to-check">
                        <a href="{{ route('payments.proof', $pending) }}" target="_blank" class="shrink-0" title="{{ __('Open the screenshot') }}">
                            <img src="{{ route('payments.proof', $pending) }}" alt="{{ __('Receipt screenshot') }}" class="h-40 w-32 rounded-lg border border-zinc-200 object-cover" />
                        </a>
                        <div class="min-w-0 flex-1 space-y-2">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <p class="text-2xl font-bold text-zinc-900 tabular-nums">&#8369;{{ number_format($pending->amountInPesos(), 2) }}</p>
                                <flux:text class="text-xs">{{ __('Sent :time', ['time' => $pending->created_at?->diffForHumans()]) }}</flux:text>
                            </div>
                            <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                                <div><dt class="inline text-zinc-500">{{ __('Receipt reference:') }}</dt> <dd class="inline font-mono font-semibold text-zinc-900" data-test="payer-reference">{{ $pending->payer_reference }}</dd></div>
                                <div><dt class="inline text-zinc-500">{{ __('Renter:') }}</dt> <dd class="inline text-zinc-900">{{ $pending->booking->renter->name }}</dd></div>
                                <div><dt class="inline text-zinc-500">{{ __('Booking:') }}</dt> <dd class="inline"><a href="{{ route('admin.bookings.show', $pending->booking) }}" wire:navigate class="text-zinc-900 hover:text-brand-700">{{ $pending->booking->reference }}</a> &middot; {{ $pending->booking->vehicle->name }}</dd></div>
                                <div><dt class="inline text-zinc-500">{{ __('Payment:') }}</dt> <dd class="inline text-zinc-900">{{ $pending->reference }}</dd></div>
                            </dl>
                            @if (in_array($pending->payer_reference, $this->reusedReceipts, true))
                                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('This reference number was sent before, on another payment. Make sure it is a new transfer.')" data-test="reused-receipt" />
                            @endif
                            <div class="flex flex-wrap gap-2 pt-1">
                                <flux:button size="sm" variant="primary" icon="check" wire:click="startApprove({{ $pending->id }})" data-test="approve-payment">{{ __('I received ₱:amount', ['amount' => number_format($pending->amountInPesos(), 2)]) }}</flux:button>
                                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="startReject({{ $pending->id }})" data-test="reject-payment">{{ __('Reject') }}</flux:button>
                            </div>
                        </div>
                    </flux:card>
                @endforeach
            </section>
        @endif

        <div class="grid gap-4 sm:grid-cols-[1fr_12rem_12rem]">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Payment or booking reference')" clearable />
            <flux:select wire:model.live="status">
                <flux:select.option value="">{{ __('Any status') }}</flux:select.option>
                @foreach (PaymentStatus::cases() as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="method">
                <flux:select.option value="">{{ __('Any method') }}</flux:select.option>
                @foreach (PaymentMethod::cases() as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <flux:error name="refund" />

        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:px-6">
            <flux:table :paginate="$this->payments">
                <flux:table.columns>
                    <flux:table.column>{{ __('Payment') }}</flux:table.column>
                    <flux:table.column>{{ __('Booking') }}</flux:table.column>
                    <flux:table.column>{{ __('Method') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($this->payments as $payment)
                        <flux:table.row :key="$payment->id">
                            <flux:table.cell>
                                <div class="font-medium text-zinc-900">{{ $payment->reference }}</div>
                                <div class="text-xs text-zinc-500">{{ $payment->created_at?->format('M j, Y g:i A') }} &middot; {{ $payment->provider }}</div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <a href="{{ route('admin.bookings.show', $payment->booking) }}" wire:navigate class="text-zinc-900 hover:text-brand-700">{{ $payment->booking->reference }}</a>
                                <div class="text-xs text-zinc-500">{{ $payment->booking->renter->name }}</div>
                            </flux:table.cell>
                            <flux:table.cell class="text-zinc-600">
                                {{ $payment->methodLabel() }}
                                @if ($payment->payer_reference)
                                    <div class="text-xs text-zinc-500">{{ __('Receipt :receipt', ['receipt' => $payment->payer_reference]) }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="font-medium text-zinc-900 tabular-nums">&#8369;{{ number_format($payment->amountInPesos(), 2) }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge size="sm" :color="$payment->status->color()">{{ $payment->isAwaitingReview() ? __('Waiting for you to check') : $payment->status->label() }}</flux:badge>
                                @if ($payment->failure_reason)
                                    <div class="mt-1 max-w-56 whitespace-normal text-xs [overflow-wrap:anywhere] text-zinc-500">{{ $payment->failure_reason }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($payment->status === PaymentStatus::RefundDue)
                                    <flux:button size="sm" wire:click="markRefunded({{ $payment->id }})" wire:confirm="{{ __('Confirm the refund was issued in the payment provider\'s dashboard?') }}">
                                        {{ __('Mark refunded') }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>

        <flux:modal name="approve-payment" class="md:w-md">
            @if ($this->approving)
                <form wire:submit="approvePayment" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Did ₱:amount from :renter arrive?', ['amount' => number_format($this->approving->amountInPesos(), 2), 'renter' => $this->approving->booking->renter->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Only confirm once you see this amount with reference :receipt in your account. Booking :reference is then confirmed, the renter and rental company are told, and CarHub holds the payout as usual.', ['receipt' => $this->approving->payer_reference, 'reference' => $this->approving->booking->reference]) }}</flux:text>
                    </div>
                    <flux:error name="review" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="confirm-approve-payment">{{ __('Yes, I received it') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal name="reject-payment" class="md:w-md">
            @if ($this->rejecting)
                <form wire:submit="rejectPayment" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Reject :renter’s payment?', ['renter' => $this->rejecting->booking->renter->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('The renter is told why, and can pay or send their receipt again. If their payment deadline has passed, they get :hours more hours.', ['hours' => RejectManualPayment::GRACE_HOURS]) }}</flux:text>
                    </div>
                    <flux:textarea wire:model="rejectReason" :label="__('Reason (the renter sees this)')" rows="3" :placeholder="__('e.g. No payment arrived with reference :receipt.', ['receipt' => $this->rejecting->payer_reference])" data-test="reject-reason" />
                    <flux:error name="review" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="danger" data-test="confirm-reject-payment">{{ __('Reject payment') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    </x-app.content>
</div>
