<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Enums\FuelLevel;
use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class StartRental
{
    public function __construct(
        protected TransitionBooking $transitions,
        protected RecordHandoverPhotos $recordPhotos,
    ) {}

    /**
     * The rental company hands the vehicle over: record the actual pickup time and the
     * vehicle's condition, with photos of any existing faults, and start the rental.
     *
     * @param  array<int, UploadedFile>  $photos
     *
     * @throws ValidationException
     */
    public function handle(Booking $booking, User $company, int $odometer, FuelLevel $fuel, ?string $notes = null, array $photos = []): Booking
    {
        if ($booking->status !== BookingStatus::Confirmed) {
            throw ValidationException::withMessages(['handover' => __('Only confirmed, paid bookings can be handed over.')]);
        }

        $earliest = $booking->pickup_at->subMinutes((int) config('carhub.handover.early_release_minutes'));

        if (now()->lt($earliest)) {
            throw ValidationException::withMessages(['handover' => __('The vehicle can be released from :time.', ['time' => $earliest->format('M j, g:i A')])]);
        }

        $this->recordPhotos->handle($booking, HandoverStage::Pickup, $photos, $company);

        return $this->transitions->handle(
            $booking,
            BookingStatus::Ongoing,
            $company,
            __('Vehicle released at :odometer km with a :fuel.', ['odometer' => number_format($odometer), 'fuel' => mb_strtolower($fuel->label())]),
            [
                'picked_up_at' => now(),
                'pickup_odometer' => $odometer,
                'pickup_fuel' => $fuel,
                'pickup_notes' => $notes,
            ],
        );
    }
}
