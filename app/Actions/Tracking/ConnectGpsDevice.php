<?php

namespace App\Actions\Tracking;

use App\Models\GpsDevice;
use App\Models\Vehicle;
use App\Support\ActivityLogger;
use Illuminate\Validation\ValidationException;

class ConnectGpsDevice
{
    /**
     * Pair a tracker with the vehicle, or issue a fresh token for the one already
     * paired (the old token stops working). Returns the plain-text token, which
     * is shown once and never stored.
     *
     * Hardware trackers that enrolled themselves manage their own token, so the
     * vehicle's tracker must be taken off first if it is one of those.
     *
     * @throws ValidationException when the vehicle carries an enrolled tracker
     */
    public function handle(Vehicle $vehicle, ?string $label = null): string
    {
        if ($vehicle->gpsDevice?->isEnrolled()) {
            throw ValidationException::withMessages(['tracker' => __('This vehicle carries an enrolled tracker, which gets its token by itself. Take it off the vehicle first.')]);
        }

        $token = GpsDevice::newToken();

        $device = $vehicle->gpsDevice ?? new GpsDevice;
        $device->vehicle()->associate($vehicle);
        $device->company_id = $vehicle->company_id;
        $device->label = $label ?? $device->label ?? __('GPS tracker');
        $device->token_hash = GpsDevice::hashToken($token);
        $device->save();

        $vehicle->setRelation('gpsDevice', $device);

        ActivityLogger::record(
            $device->wasRecentlyCreated ? 'tracker.connected' : 'tracker.token_reissued',
            __('GPS tracker :action for the :vehicle.', ['action' => $device->wasRecentlyCreated ? __('connected') : __('given a new token'), 'vehicle' => $vehicle->name]),
            $vehicle,
        );

        return $token;
    }
}
