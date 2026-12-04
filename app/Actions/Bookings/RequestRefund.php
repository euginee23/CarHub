<?php

namespace App\Actions\Bookings;

use App\Enums\PayoutStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\RefundRequested;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class RequestRefund
{
    /**
     * The renter tells CarHub something is wrong (they never got the car, or
     * it is the wrong or a broken one) and asks for their money back. CarHub
     * keeps holding the payment, which cannot be released to the rental
     * company until an administrator refunds the renter or declines the request.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, string $reason): Booking
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['refundRequest' => __('Only the renter on the booking can ask for a refund.')]);
        }

        if ($booking->refund_requested_at !== null) {
            throw ValidationException::withMessages(['refundRequest' => __('You already asked for a refund on this booking. Contact CarHub if anything changed.')]);
        }

        if (! in_array($booking->payoutStatus(), [PayoutStatus::Held, PayoutStatus::Ready], true)) {
            throw ValidationException::withMessages(['refundRequest' => __('CarHub no longer holds the payment for this booking, so a refund cannot be requested here. Contact CarHub instead.')]);
        }

        $booking->forceFill([
            'refund_requested_at' => now(),
            'refund_request_reason' => trim($reason),
        ])->save();

        ActivityLogger::record('booking.refund_requested', __(':renter asked for a refund on booking :reference.', [
            'renter' => $renter->name,
            'reference' => $booking->reference,
        ]), $booking, ['reason' => $booking->refund_request_reason], $renter);

        Notification::send(User::where('role', UserRole::Admin)->get(), new RefundRequested($booking));
        $booking->company->notify(new RefundRequested($booking));

        return $booking;
    }
}
