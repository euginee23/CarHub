<?php

namespace App\Actions\Bookings;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\BookingRequested;
use App\Services\Availability\AvailabilityChecker;
use App\Services\Pricing\RentalQuote;
use App\Support\Geo;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateBookingRequest
{
    public function __construct(
        protected AvailabilityChecker $availability,
        protected TransitionBooking $transitions,
        protected ApproveBooking $approveBooking,
    ) {}

    /**
     * Validate the requested schedule and record a booking request. Instant-book
     * vehicles are approved straight away; the rest wait for the rental company.
     * When the rental company limits how far the vehicle may go, the renter must
     * pin their destination, and one beyond the free area adds its fee to the price.
     *
     * @param  array{name: string, latitude?: float|null, longitude?: float|null}|null  $destination
     *
     * @throws ValidationException
     */
    public function handle(User $renter, Vehicle $vehicle, CarbonInterface $pickup, CarbonInterface $return, ?string $notes = null, ?array $destination = null): Booking
    {
        if (! $renter->isRenter()) {
            throw ValidationException::withMessages(['schedule' => __('Only renter accounts can book vehicles.')]);
        }

        if (! $renter->hasVerifiedIdentity()) {
            throw ValidationException::withMessages(['schedule' => __('Two approved government IDs are required before you can book.')]);
        }

        if (! $renter->hasCompleteRenterProfile()) {
            throw ValidationException::withMessages(['schedule' => __('Add your address, birthday and an emergency contact before booking.')]);
        }

        if ($vehicle->company_id === $renter->id) {
            throw ValidationException::withMessages(['schedule' => __('You cannot book your own vehicle.')]);
        }

        if ($errors = $this->availability->scheduleErrors($pickup, $return)) {
            throw ValidationException::withMessages(['schedule' => $errors]);
        }

        $alreadyRequested = $renter->bookings()
            ->whereBelongsTo($vehicle)
            ->whereIn('status', [BookingStatus::Requested, ...BookingStatus::holding()])
            ->overlapping($pickup, $return)
            ->exists();

        if ($alreadyRequested) {
            throw ValidationException::withMessages(['schedule' => __('You already have a booking for this vehicle on those dates.')]);
        }

        $destinationKm = $this->destinationKm($vehicle, $destination);

        $booking = DB::transaction(function () use ($renter, $vehicle, $pickup, $return, $notes, $destination, $destinationKm): Booking {
            // Lock the vehicle so two renters cannot slip through the check at once.
            $vehicle = Vehicle::whereKey($vehicle->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->availability->isAvailable($vehicle, $pickup, $return)) {
                throw ValidationException::withMessages(['schedule' => __('This vehicle is not available for all of those dates. Try different days.')]);
            }

            $quote = RentalQuote::for($vehicle, $pickup, $return, $destinationKm);

            $booking = new Booking([
                'pickup_at' => $pickup,
                'return_at' => $return,
                'pickup_location' => $vehicle->location,
                'destination' => $destination['name'] ?? null,
                'destination_latitude' => $destination['latitude'] ?? null,
                'destination_longitude' => $destination['longitude'] ?? null,
                'destination_km' => $destinationKm === null ? null : round($destinationKm, 1),
                'daily_rate' => $quote->dailyRate,
                'days' => $quote->days,
                'out_of_area_fee' => $quote->outOfAreaFee,
                'subtotal' => $quote->subtotal,
                'service_fee' => $quote->serviceFee,
                'total' => $quote->total,
                'renter_notes' => $notes,
            ]);

            $booking->forceFill([
                'renter_id' => $renter->id,
                'company_id' => $vehicle->company_id,
                'vehicle_id' => $vehicle->id,
                'status' => BookingStatus::Requested,
            ])->save();

            $this->transitions->record($booking, null, BookingStatus::Requested, $renter);

            return $booking;
        });

        if ($vehicle->instant_book) {
            return $this->approveBooking->handle($booking, note: __('Approved automatically — instant book.'));
        }

        $booking->company->notify(new BookingRequested($booking));

        return $booking;
    }

    /**
     * How far the pinned destination is from the vehicle's pickup point, in a
     * straight line. A vehicle with a travel limit needs a pinned destination.
     *
     * @param  array{name: string, latitude?: float|null, longitude?: float|null}|null  $destination
     *
     * @throws ValidationException
     */
    protected function destinationKm(Vehicle $vehicle, ?array $destination): ?float
    {
        $latitude = $destination['latitude'] ?? null;
        $longitude = $destination['longitude'] ?? null;
        $vehicleIsPinned = $vehicle->latitude !== null && $vehicle->longitude !== null;

        if ($vehicle->hasTravelLimit() && $vehicleIsPinned && (blank($destination['name'] ?? null) || $latitude === null || $longitude === null)) {
            throw ValidationException::withMessages(['destination' => __('This rental company limits how far the car may go. Tell them where you are headed and pin it on the map.')]);
        }

        if ($latitude === null || $longitude === null || ! $vehicleIsPinned) {
            return null;
        }

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            throw ValidationException::withMessages(['destination' => __('Pin your destination on the map again.')]);
        }

        return Geo::distanceInKm($vehicle->latitude, $vehicle->longitude, $latitude, $longitude);
    }
}
