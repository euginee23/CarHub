<?php

namespace App\Actions\Bookings;

use App\Models\Booking;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

class SettleExcessDistanceFee
{
    /**
     * The rental company records that the renter paid the extra distance fee for
     * taking the vehicle beyond the agreed area. It is paid to the company
     * directly at return, since CarHub only collects the price agreed up front.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $company): Booking
    {
        if ($company->id !== $booking->company_id) {
            throw ValidationException::withMessages(['excessFee' => __('Only the rental company can record this payment.')]);
        }

        if (! $booking->owesExcessDistanceFee()) {
            throw ValidationException::withMessages(['excessFee' => __('There is no unpaid extra distance fee on this booking.')]);
        }

        $booking->forceFill(['excess_fee_settled_at' => now()])->save();

        ActivityLogger::record(
            'booking.excess_fee_settled',
            __('Recorded the ₱:amount extra distance fee on :reference as paid', ['amount' => number_format($booking->excess_distance_fee), 'reference' => $booking->reference]),
            $booking,
            ['amount' => $booking->excess_distance_fee],
            $company,
        );

        return $booking;
    }
}
