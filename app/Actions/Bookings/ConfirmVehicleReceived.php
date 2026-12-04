<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Enums\PayoutStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\PayoutUpdated;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class ConfirmVehicleReceived
{
    /**
     * The renter confirms they really have the vehicle. This is what lets an
     * administrator release the payment CarHub has been holding to the rental
     * company, so a company that never hands over a car is never paid for it.
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter): Booking
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['receipt' => __('Only the renter on the booking can confirm they have the vehicle.')]);
        }

        if ($booking->renterConfirmedPickup()) {
            throw ValidationException::withMessages(['receipt' => __('You already confirmed you have the vehicle.')]);
        }

        if (! in_array($booking->status, [BookingStatus::Ongoing, BookingStatus::Completed], true)) {
            throw ValidationException::withMessages(['receipt' => __('You can confirm once the rental company has handed the vehicle over to you.')]);
        }

        $booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

        ActivityLogger::record('booking.vehicle_received', __(':renter confirmed they have the vehicle for booking :reference.', [
            'renter' => $renter->name,
            'reference' => $booking->reference,
        ]), $booking, actor: $renter);

        $booking->company->notify(new PayoutUpdated($booking, PayoutStatus::Ready));
        Notification::send(User::where('role', UserRole::Admin)->get(), new PayoutUpdated($booking, PayoutStatus::Ready));

        return $booking;
    }
}
