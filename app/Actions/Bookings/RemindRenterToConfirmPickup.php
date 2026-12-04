<?php

namespace App\Actions\Bookings;

use App\Models\Booking;
use App\Models\User;
use App\Notifications\VehicleReceiptReminder;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class RemindRenterToConfirmPickup
{
    /**
     * An administrator nudges the renter to confirm they have the vehicle. Only
     * useful once the rental company has recorded the handover, which is when
     * the renter's confirm button appears.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can remind renters.'));
        }

        if (! $booking->renter->can('confirmReceipt', $booking)) {
            throw ValidationException::withMessages(['reminder' => $booking->renterConfirmedPickup()
                ? __('The renter already confirmed they have the vehicle.')
                : __('The rental company has not recorded the handover yet, so the renter cannot confirm.')]);
        }

        $booking->renter->notify(new VehicleReceiptReminder($booking));

        ActivityLogger::record('booking.receipt_reminder', __('Reminded :renter to confirm they have the vehicle for booking :reference.', [
            'renter' => $booking->renter->name,
            'reference' => $booking->reference,
        ]), $booking, actor: $administrator);

        return $booking;
    }
}
