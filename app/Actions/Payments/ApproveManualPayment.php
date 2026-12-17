<?php

namespace App\Actions\Payments;

use App\Models\Payment;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ApproveManualPayment
{
    public function __construct(protected ValidatePayment $validatePayment) {}

    /**
     * An administrator found the renter's money in the account the QR belongs
     * to. Recording that is what makes ManualGateway report the payment as paid,
     * so ValidatePayment confirms the booking exactly as it does for PayMongo:
     * the renter and rental company are told, and CarHub holds the payout. Money
     * for a booking that has closed in the meantime becomes a refund due.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Payment $payment, User $administrator): Payment
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can confirm payments.'));
        }

        if (! $payment->isManual() || ! $payment->canStillSettle() || $payment->reviewed_at !== null) {
            throw ValidationException::withMessages(['review' => __('This payment was already checked.')]);
        }

        $payment->forceFill(['reviewed_by' => $administrator->id, 'reviewed_at' => now()])->save();

        $payment = $this->validatePayment->handle($payment);

        ActivityLogger::record('payment.approved', __(':admin confirmed QR payment :reference of ₱:amount (receipt :receipt).', [
            'admin' => $administrator->name,
            'reference' => $payment->reference,
            'amount' => number_format($payment->amountInPesos(), 2),
            'receipt' => $payment->payer_reference,
        ]), $payment, ['status' => $payment->status->value], $administrator);

        return $payment;
    }
}
