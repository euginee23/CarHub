<?php

namespace App\Actions\Tracking;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\GpsDevice;
use Carbon\CarbonImmutable;

class RecordVehicleLocations
{
    /**
     * Store the fixes a tracker reported. The tracker's latest position is always
     * kept, so admins and the owning rental company can see where it is right now.
     * Trip history (VehicleLocation) is only kept while the vehicle is out on a
     * rental — renters consent to tracking for the trip, not beyond it — so
     * outside an ongoing rental the fixes add nothing to it. Returns how many
     * fixes went into trip history.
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

        return $rows->count();
    }
}
