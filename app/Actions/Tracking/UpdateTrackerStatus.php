<?php

namespace App\Actions\Tracking;

use App\Models\GpsDevice;

class UpdateTrackerStatus
{
    /**
     * Keep the state a tracker reported with its latest ping: whether its GPS has
     * a fix, how many satellites it uses, its battery charge and mobile signal.
     * Only the values it sent are changed, so trackers that report less keep
     * what they had.
     *
     * @param  array{fix?: bool, satellites?: int|null, hdop?: float|null, battery?: int|null, signal?: int|null, network?: string|null, firmware?: string|null}  $status
     */
    public function handle(GpsDevice $device, array $status): GpsDevice
    {
        $columns = [
            'fix' => 'gps_fix',
            'satellites' => 'satellites',
            'hdop' => 'hdop',
            'battery' => 'battery_percent',
            'signal' => 'signal_dbm',
            'network' => 'network',
            'firmware' => 'firmware',
        ];

        $changes = [];

        foreach ($columns as $key => $column) {
            if (array_key_exists($key, $status)) {
                $changes[$column] = $status[$key];
            }
        }

        if ($changes !== []) {
            $device->forceFill($changes)->save();
        }

        return $device;
    }
}
