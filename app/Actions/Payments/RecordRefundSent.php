<?php

namespace App\Actions\Payments;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\RefundSent;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordRefundSent
{
    public function __construct(protected MarkPaymentRefunded $markPaymentRefunded) {}

    /**
     * An administrator sent a refund to the account the renter gave and records
     * the transfer reference, so the renter knows exactly where their money
     * went and can check it against their GCash, Maya or bank history.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator, string $reference): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can record refunds.'));
        }

        if (! $booking->refundAwaitingTransfer()) {
            throw ValidationException::withMessages(['refundSent' => __('There is no refund waiting to be sent on this booking.')]);
        }

        $account = $booking->refundAccount();

        if ($account === null) {
            throw ValidationException::withMessages(['refundSent' => __('The renter has not said where to send the refund yet. They were asked on their trip page.')]);
        }

        $reference = trim($reference);

        DB::transaction(function () use ($booking, $administrator, $reference, $account): void {
            $booking->forceFill([
                'refund_sent_at' => now(),
                'refund_reference' => $reference,
            ])->save();

            $payment = $booking->payments()->where('status', PaymentStatus::RefundDue)->first();

            if ($payment !== null) {
                $this->markPaymentRefunded->handle($payment, $administrator, __('Sent to :account, reference :reference.', ['account' => $account->describe(), 'reference' => $reference]));
            }
        });

        ActivityLogger::record('payout.refund_sent', __('Refund of ₱:total for booking :reference sent to :account (reference :transfer).', [
            'total' => number_format($booking->total),
            'reference' => $booking->reference,
            'account' => $account->describe(masked: true),
            'transfer' => $reference,
        ]), $booking, ['reference' => $reference], $administrator);

        $booking->renter->notify(new RefundSent($booking));

        return $booking;
    }
}
