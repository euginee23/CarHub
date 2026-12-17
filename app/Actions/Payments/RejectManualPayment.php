<?php

namespace App\Actions\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\ManualPaymentRejected;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RejectManualPayment
{
    /**
     * How long a renter has to send a corrected payment when the deadline passed while CarHub was checking.
     */
    public const int GRACE_HOURS = 2;

    /**
     * An administrator could not find the renter's money (a wrong reference, a
     * different amount, or nothing arrived). The payment fails with the reason,
     * and the renter can pay or send their receipt again. If the payment deadline
     * passed while CarHub was checking, the renter gets GRACE_HOURS more, never
     * past the end of the rental.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Payment $payment, User $administrator, string $reason): Payment
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can reject payments.'));
        }

        $reason = trim($reason);

        $payment = DB::transaction(function () use ($payment, $administrator, $reason): Payment {
            $payment = Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $payment->isAwaitingReview()) {
                throw ValidationException::withMessages(['review' => __('This payment was already checked.')]);
            }

            $payment->forceFill([
                'status' => PaymentStatus::Failed,
                'failure_reason' => $reason,
                'reviewed_by' => $administrator->id,
                'reviewed_at' => now(),
            ])->save();

            $booking = $payment->booking;

            if ($booking->payment_due_at?->isPast()) {
                $booking->forceFill(['payment_due_at' => now()->addHours(self::GRACE_HOURS)->min($booking->return_at)])->save();
            }

            return $payment;
        });

        ActivityLogger::record('payment.rejected', __(':admin rejected QR payment :reference: :reason', [
            'admin' => $administrator->name,
            'reference' => $payment->reference,
            'reason' => $reason,
        ]), $payment, ['receipt' => $payment->payer_reference], $administrator);

        $payment->booking->renter->notify(new ManualPaymentRejected($payment));

        return $payment;
    }
}
