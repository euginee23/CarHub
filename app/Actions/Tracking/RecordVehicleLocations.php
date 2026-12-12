<?php

namespace App\Actions\Tracking;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\GpsDevice;
use App\Notifications\VehicleLeftTravelArea;
use Carbon\CarbonImmutable;

class RecordVehicleLocations
{
    /**
     * Store the fixes a tracker reported. The tracker's latest position is always
     * kept, so admins and the owning rental company can see where it is right now.
     * Trip history (VehicleLocation) is only kept while the vehicle is out on a
     * rental — renters consent to tracking for the trip, not beyond it — so
     * outside an ongoing rental the fixes add nothing to it. During a rental it
     * also tracks how far from the pickup point the vehicle has gone, and tells
     * the renter and the rental company the first time it leaves the agreed area.
     * Returns how many fixes went into trip history.
     *
     * @param  array<int, array{lat: float, lng: float, speed?: float|null, heading?: int|null, recorded_at?: string|null}>  $pings
     */
    public function handle(GpsDevice $device, array $pings): int
    {
        $fixes = collect($pings)
            ->map(fn (array $ping) => [
                'latitude' => round((float) $ping['lat'], 7),
                'longitude' => round((float) $ping['lng'], 7),
                'speed_kph' => isset($ping['speed']) ? round((float) $ping['speed'], 2) : null,
                'heading' => isset($ping['heading']) ? (int) $ping['heading'] : null,
                // Trackers usually send UTC; rows are inserted as plain strings, so bring the fix onto the app's clock first.
                'recorded_at' => CarbonImmutable::parse($ping['recorded_at'] ?? now())->setTimezone(now()->getTimezone())->min(now()),
            ])
            ->sortBy('recorded_at')
            ->values();

        $latest = $fixes->last();

        $device->forceFill([
            'last_seen_at' => now(),
            ...($latest === null ? [] : [
                'last_latitude' => $latest['latitude'],
                'last_longitude' => $latest['longitude'],
                'last_fix_at' => $latest['recorded_at'],
            ]),
        ])->save();

        $booking = $latest === null || $device->vehicle_id === null ? null : Booking::where('vehicle_id', $device->vehicle_id)
            ->where('status', BookingStatus::Ongoing)
            ->first();

        if ($booking === null) {
            return 0;
        }

        // Buffered fixes from before the trip started are not the renter's trip.
        $start = CarbonImmutable::parse($booking->picked_up_at ?? $booking->pickup_at);

        $rows = $fixes->map(fn (array $fix) => [
            ...$fix,
            'vehicle_id' => $device->vehicle_id,
            'booking_id' => $booking->id,
            'recorded_at' => $fix['recorded_at']->max($start),
            'created_at' => now(),
        ]);

        $booking->locations()->insert($rows->all());

        $this->trackReach($booking, $fixes->all());

        return $rows->count();
    }

    /**
     * Keep the farthest distance from the pickup point up to date, and flag the
     * first fix beyond the agreed travel area.
     *
     * @param  array<int, array{latitude: float, longitude: float}>  $fixes
     */
    protected function trackReach(Booking $booking, array $fixes): void
    {
        $farthestKm = collect($fixes)
            ->map(fn (array $fix) => $booking->distanceFromPickupKm($fix['latitude'], $fix['longitude']))
            ->filter(fn (?float $km) => $km !== null)
            ->max();

        if ($farthestKm === null || ($booking->farthest_km !== null && $farthestKm <= $booking->farthest_km)) {
            return;
        }

        $allowedReach = $booking->allowedReachKm();
        $justLeft = $allowedReach !== null && $farthestKm > $allowedReach && $booking->left_area_at === null;

        $booking->forceFill([
            'farthest_km' => round($farthestKm, 1),
            ...($justLeft ? ['left_area_at' => now()] : []),
        ])->save();

        if ($justLeft) {
            $booking->renter->notify(new VehicleLeftTravelArea($booking, $farthestKm));
            $booking->company->notify(new VehicleLeftTravelArea($booking, $farthestKm));
        }
    }
}
