<?php

namespace App\Actions\Tracking;

use App\Models\GpsDevice;
use App\Models\User;
use App\Support\ActivityLogger;

class ResetTrackerPairing
{
    /**
     * Revoke an enrolled tracker's token so it can enroll again. The tracker's
     * next ping is refused, and it then enrolls by IMEI and gets a fresh token,
     * keeping its company and vehicle. Use it when a tracker lost its memory
     * (and keeps being refused enrollment) or its token may have leaked.
     */
    public function handle(GpsDevice $device, User $administrator): GpsDevice
    {
        $device->forceFill(['token_hash' => null])->save();

        ActivityLogger::record(
            'tracker.pairing_reset',
            __('The pairing of tracker :tracker was reset; it will enroll again.', ['tracker' => $device->displayName()]),
            $device,
            actor: $administrator,
        );

        return $device;
    }
}
