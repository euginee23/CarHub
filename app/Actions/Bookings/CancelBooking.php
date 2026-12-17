<?php

namespace App\Actions\Bookings;

use App\Actions\Payments\AbandonPayment;
use App\Actions\Payments\ValidatePayment;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class CancelBooking
{
    public function __construct(
        protected TransitionBooking $transitions,
        protected ValidatePayment $validatePayment,
        protected AbandonPayment $abandonPayment,
    ) {}

    /**
     * Cancel a booking before any payment has been taken, closing any checkout
     * the renter left open so it can no longer be paid.
     *
     * Open checkouts are checked with the gateway first: a renter who has just
     * paid keeps the car instead of losing it to a webhook that has not landed yet.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $actor, ?string $reason = null): Booking
    {
        $this->settleOpenCheckouts($booking);

        $booking->refresh();

        if ($booking->status === BookingStatus::Confirmed) {
            throw ValidationException::withMessages(['booking' => __('Your payment has already gone through, so your booking is confirmed and can no longer be cancelled here.')]);
        }

        if ($booking->hasPaymentAwaitingReview()) {
            throw ValidationException::withMessages(['booking' => __('CarHub is checking the payment you sent, so the booking cannot be cancelled now. If it is confirmed and you cannot go, request a refund.')]);
        }

        if (! $booking->isCancellableByRenter()) {
            throw ValidationException::withMessages(['booking' => __('This booking can no longer be cancelled here.')]);
        }

        $booking = $this->transitions->handle($booking, BookingStatus::Cancelled, $actor, $reason, [
            'cancelled_at' => now(),
            'cancelled_by' => $actor->id,
            'cancellation_reason' => $reason,
        ]);

        $booking->payments()->where('status', PaymentStatus::Pending)->get()
            ->each(fn (Payment $payment) => $this->abandonPayment->handle($payment));

        return $booking;
    }

    /**
     * Ask the gateway whether any checkout still open on the booking was paid.
     */
    protected function settleOpenCheckouts(Booking $booking): void
    {
        $booking->payments()->where('status', PaymentStatus::Pending)->whereNotNull('provider_checkout_id')->get()
            ->each(function (Payment $payment): void {
                try {
                    $this->validatePayment->handle($payment);
                } catch (Throwable $exception) {
                    Log::warning('Could not check a payment before cancelling its booking.', ['payment' => $payment->reference, 'exception' => $exception->getMessage()]);
                }
            });
    }
}
