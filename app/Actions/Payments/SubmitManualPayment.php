<?php

namespace App\Actions\Payments;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\ManualPaymentSubmitted;
use App\Services\Payments\ManualGateway;
use App\Support\ActivityLogger;
use App\Support\PaymentSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SubmitManualPayment
{
    public function __construct(
        protected StartPayment $startPayment,
        protected PaymentSettings $settings,
    ) {}

    /**
     * The renter paid by scanning the administrator's QR and sends the reference
     * number and a screenshot of their receipt. CarHub cannot see that money, so
     * the payment waits for an administrator to find it and approve it. Until
     * then the booking stays awaiting payment with its car held: it does not
     * expire and the renter cannot cancel it.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, string $payerReference, UploadedFile $proof): Payment
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['payment' => __('Only the renter on the booking can pay for it.')]);
        }

        if (! $this->settings->usesManualQr()) {
            throw ValidationException::withMessages(['payment' => __('Paying by QR is turned off right now. Refresh the page to pay another way.')]);
        }

        if ($booking->payments()->awaitingReview()->exists()) {
            throw ValidationException::withMessages(['payment' => __('You already sent a payment for this booking. CarHub is checking it.')]);
        }

        $path = $proof->store('payment-proofs/'.$booking->id, Payment::PROOF_DISK);

        if ($path === false) {
            throw ValidationException::withMessages(['paymentProof' => __('Your screenshot could not be saved. Please try again.')]);
        }

        try {
            $payment = $this->startPayment->handle($booking, new ManualGateway);
        } catch (ValidationException $exception) {
            Storage::disk(Payment::PROOF_DISK)->delete($path);

            throw $exception;
        }

        $payment->forceFill([
            'payer_reference' => trim($payerReference),
            'proof_path' => $path,
        ])->save();

        ActivityLogger::record('payment.submitted', __(':renter sent payment :reference of ₱:amount by QR (receipt :receipt); waiting for an administrator to check it.', [
            'renter' => $renter->name,
            'reference' => $payment->reference,
            'amount' => number_format($payment->amountInPesos(), 2),
            'receipt' => $payment->payer_reference,
        ]), $payment, ['booking' => $booking->reference], $renter);

        Notification::send(User::where('role', UserRole::Admin)->get(), new ManualPaymentSubmitted($payment));

        return $payment;
    }
}
