<?php

namespace App\Actions\Tracking;

use App\Models\GpsDevice;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;

class EnrollTracker
{
    /**
     * Register a hardware tracker by its modem's IMEI and give it a token, so it
     * appears on the admin Trackers page without anyone pairing it by hand.
     *
     * A tracker that already holds a token is refused (null is returned): knowing
     * an IMEI must not be enough to take over a working tracker. To let it enroll
     * again, for example after its memory was wiped, an admin resets its pairing
     * (ResetTrackerPairing). Returns the plain-text token, which is never stored.
     */
    public function handle(string $imei, ?string $model = null, ?string $firmware = null): ?string
    {
        return DB::transaction(function () use ($imei, $model, $firmware): ?string {
            $device = GpsDevice::where('imei', $imei)->lockForUpdate()->first();

            if ($device?->token_hash !== null) {
                return null;
            }

            $token = GpsDevice::newToken();
            $isNew = $device === null;

            $device ??= new GpsDevice;
            $device->forceFill([
                'imei' => $imei,
                'model' => $model ?? $device->model,
                'firmware' => $firmware ?? $device->firmware,
                'token_hash' => GpsDevice::hashToken($token),
                'last_seen_at' => now(),
            ])->save();

            ActivityLogger::record(
                $isNew ? 'tracker.enrolled' : 'tracker.re_enrolled',
                $isNew
                    ? __('Tracker :tracker connected for the first time.', ['tracker' => $device->displayName()])
                    : __('Tracker :tracker enrolled again after its pairing was reset.', ['tracker' => $device->displayName()]),
                $device,
                ['imei' => $imei, 'firmware' => $device->firmware],
            );

            return $token;
        });
    }
}
