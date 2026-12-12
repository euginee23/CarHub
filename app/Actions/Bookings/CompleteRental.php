<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Enums\FuelLevel;
use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteRental
{
    public function __construct(
        protected TransitionBooking $transitions,
        protected RecordHandoverPhotos $recordPhotos,
    ) {}

    /**
     * The rental company takes the vehicle back: record the return time and condition,
     * with photos of any new faults, and close the rental. Tracking stops, and the
     * vehicle is free to book again. When the GPS tracker placed the vehicle beyond
     * the agreed travel area, the extra distance fee the renter owes is recorded.
     *
     * @param  array<int, UploadedFile>  $photos
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $company, int $odometer, FuelLevel $fuel, ?string $notes = null, array $photos = []): Booking
    {
        if ($booking->status !== BookingStatus::Ongoing) {
            throw ValidationException::withMessages(['handover' => __('Only vehicles out on a rental can be returned.')]);
        }

        if ($booking->pickup_odometer !== null && $odometer < $booking->pickup_odometer) {
            throw ValidationException::withMessages(['returnOdometer' => __('The odometer cannot read less than at pickup (:km km).', ['km' => number_format($booking->pickup_odometer)])]);
        }

        $this->recordPhotos->handle($booking, HandoverStage::Return, $photos, $company);

        return DB::transaction(function () use ($booking, $company, $odometer, $fuel, $notes): Booking {
            $booking->vehicle()->increment('trips_count');

            $distance = $booking->pickup_odometer !== null ? $odometer - $booking->pickup_odometer : null;

            return $this->transitions->handle(
                $booking,
                BookingStatus::Completed,
                $company,
                $distance !== null
                    ? __('Vehicle returned at :odometer km (:distance km driven) with a :fuel.', ['odometer' => number_format($odometer), 'distance' => number_format($distance), 'fuel' => mb_strtolower($fuel->label())])
                    : __('Vehicle returned with a :fuel.', ['fuel' => mb_strtolower($fuel->label())]),
                [
                    'returned_at' => now(),
                    'return_odometer' => $odometer,
                    'return_fuel' => $fuel,
                    'return_notes' => $notes,
                    'excess_distance_fee' => $booking->excessFeeFor($booking->farthest_km),
                ],
            );
        });
    }
}
