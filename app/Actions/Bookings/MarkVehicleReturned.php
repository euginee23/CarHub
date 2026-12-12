<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\VehicleReturnedByRenter;
use App\Support\ActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class MarkVehicleReturned
{
    public function __construct(protected RecordHandoverPhotos $recordPhotos) {}

    /**
     * The renter says they left the vehicle and its keys back with the rental
     * company, optionally with photos of how they left it. The company is asked
     * to inspect it and record the return, which is what ends the rental.
     *
     * @param  array<int, UploadedFile>  $photos
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $renter, ?string $notes = null, array $photos = []): Booking
    {
        if ($renter->id !== $booking->renter_id) {
            throw ValidationException::withMessages(['return' => __('Only the renter on the booking can say the vehicle was returned.')]);
        }

        if ($booking->status !== BookingStatus::Ongoing) {
            throw ValidationException::withMessages(['return' => __('Only a vehicle out on a rental can be returned.')]);
        }

        if ($booking->renter_returned_at !== null) {
            throw ValidationException::withMessages(['return' => __('You already told the rental company you returned the vehicle.')]);
        }

        $this->recordPhotos->handle($booking, HandoverStage::RenterReturn, $photos, $renter);

        $booking->forceFill([
            'renter_returned_at' => now(),
            'renter_return_notes' => filled($notes) ? trim((string) $notes) : null,
        ])->save();

        ActivityLogger::record('booking.renter_returned', __(':renter said they returned the vehicle for booking :reference.', [
            'renter' => $renter->name,
            'reference' => $booking->reference,
        ]), $booking, array_filter(['photos' => count($photos)]), $renter);

        $booking->company->notify(new VehicleReturnedByRenter($booking));

        return $booking;
    }
}
