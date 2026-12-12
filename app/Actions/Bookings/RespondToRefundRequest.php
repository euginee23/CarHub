<?php

namespace App\Actions\Bookings;

use App\Models\Booking;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

class RespondToRefundRequest
{
    /**
     * The rental company tells CarHub its side of a refund request, e.g. that the
     * renter drove off with the car. An administrator reads it next to the handover
     * photos, the renter's own confirmation, and the GPS trip before deciding.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $company, string $response): Booking
    {
        if ($company->id !== $booking->company_id) {
            throw ValidationException::withMessages(['refundResponse' => __('Only the rental company on the booking can answer the refund request.')]);
        }

        if (! $booking->hasOpenRefundRequest()) {
            throw ValidationException::withMessages(['refundResponse' => __('There is no open refund request on this booking.')]);
        }

        if ($booking->refund_company_responded_at !== null) {
            throw ValidationException::withMessages(['refundResponse' => __('You already answered this refund request. Contact CarHub if anything changed.')]);
        }

        $booking->forceFill([
            'refund_company_response' => trim($response),
            'refund_company_responded_at' => now(),
        ])->save();

        ActivityLogger::record('booking.refund_answered', __(':company answered the refund request on booking :reference.', [
            'company' => $company->displayName(),
            'reference' => $booking->reference,
        ]), $booking, ['response' => $booking->refund_company_response], $company);

        return $booking;
    }
}
