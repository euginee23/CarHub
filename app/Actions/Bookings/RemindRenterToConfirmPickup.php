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
     * An administrator nudges the renter to confirm they have the vehicle, once
     * they should have it: the handover is recorded or the pickup time has come.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $administrator): Booking
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can remind renters.'));
        }

        if (! $booking->awaitingRenterConfirmation()) {
            throw ValidationException::withMessages(['reminder' => $booking->renterConfirmedPickup()
                ? __('The renter already confirmed they have the vehicle.')
                : __('Pickup is not due yet, so there is nothing to remind the renter about.')]);
        }

        $booking->renter->notify(new VehicleReceiptReminder($booking));

        ActivityLogger::record('booking.receipt_reminder', __('Reminded :renter to confirm they have the vehicle for booking :reference.', [
            'renter' => $booking->renter->name,
            'reference' => $booking->reference,
        ]), $booking, actor: $administrator);

        return $booking;
    }
}
