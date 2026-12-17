<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentMethod;
use App\Models\Payment;

/**
 * Payments made by scanning the administrator's own GCash, Maya or bank QR,
 * used while System settings is switched to manual QR. CarHub cannot see that
 * money, so the "gateway" is the administrator: a payment counts as paid only
 * once an administrator approved it (ApproveManualPayment sets reviewed_at),
 * and ValidatePayment then confirms the booking as it does for PayMongo.
 */
class ManualGateway implements PaymentGateway
{
    /**
     * The provider stored on manual QR payments.
     */
    public const string NAME = 'manual';

    /**
     * The name stored on payments made through this gateway.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * There is no hosted page: the renter pays and sends their receipt from checkout.
     */
    public function createCheckout(Payment $payment): CheckoutSession
    {
        return new CheckoutSession(
            id: 'manual_'.$payment->reference,
            url: route('trips.checkout', $payment->booking),
        );
    }

    /**
     * Paid once an administrator found the money and approved it; until then, still waiting.
     */
    public function retrieveCheckout(Payment $payment): CheckoutResult
    {
        $approved = $payment->reviewed_at !== null && $payment->canStillSettle();

        return new CheckoutResult(
            paid: $approved,
            paymentId: $approved ? $payment->payer_reference : null,
            amount: $approved ? $payment->amount : null,
            currency: $approved ? $payment->currency : null,
            referenceNumber: $payment->booking->reference,
            raw: ['reviewed_by' => $payment->reviewed_by, 'payer_reference' => $payment->payer_reference],
            method: $approved ? PaymentMethod::ManualQr : null,
        );
    }

    /**
     * Nothing to close: the QR is the administrator's own and stays valid.
     */
    public function expireCheckout(Payment $payment): void {}
}
