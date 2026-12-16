<?php

namespace App\Actions\Bookings;

use App\Enums\PayoutStatus;
use App\Enums\RefundRequestType;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\RefundRequested;
use App\Support\ActivityLogger;
use App\Support\TransferAccount;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class RequestRefund
{
    /**
     * The renter asks for their money back before they have the car: an
     * emergency means they can no longer use the booking, or something is
     * wrong (they never got the car, or it is the wrong or a broken one). They say
     * which GCash, Maya or bank account it should go to. CarHub keeps holding
     * the payment, which cannot be released to the rental company until an
     * administrator refunds the renter or declines the request. Once the
     * renter has confirmed they have the car, refunds are closed: both sides
     * have then agreed the rental went ahead.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, RefundRequestType $type, string $reason, TransferAccount $account): Booking
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['refundRequest' => __('Only the renter on the booking can ask for a refund.')]);
        }

        if ($booking->refund_requested_at !== null) {
            throw ValidationException::withMessages(['refundRequest' => __('You already asked for a refund on this booking. Contact CarHub if anything changed.')]);
        }

        if ($booking->renter_confirmed_pickup_at !== null) {
            throw ValidationException::withMessages(['refundRequest' => __('You confirmed you have the car, so this booking can no longer be refunded. For a problem with the car, contact the rental company or use Get help.')]);
        }

        if ($booking->payoutStatus() !== PayoutStatus::Held) {
            throw ValidationException::withMessages(['refundRequest' => __('CarHub no longer holds the payment for this booking, so a refund cannot be requested here. Contact CarHub instead.')]);
        }

        $booking->setRefundAccount($account);
        $booking->forceFill([
            'refund_requested_at' => now(),
            'refund_request_type' => $type,
            'refund_request_reason' => trim($reason),
        ])->save();

        ActivityLogger::record('booking.refund_requested', __(':renter asked for a refund on booking :reference.', [
            'renter' => $renter->name,
            'reference' => $booking->reference,
        ]), $booking, ['type' => $type->value, 'reason' => $booking->refund_request_reason], $renter);

        Notification::send(User::where('role', UserRole::Admin)->get(), new RefundRequested($booking));
        $booking->company->notify(new RefundRequested($booking));

        return $booking;
    }
}
