<?php

namespace App\Http\Controllers\Api;

use App\Actions\Tracking\RecordVehicleLocations;
use App\Actions\Tracking\UpdateTrackerStatus;
use App\Http\Controllers\Controller;
use App\Models\GpsDevice;
use App\Support\TrackerRequestLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Receives GPS fixes from a vehicle's tracker (e.g. an ESP32 with a GPS module).
 *
 * The device sends JSON with its token from the rental company's vehicle page:
 *
 *     POST /api/v1/tracking/pings
 *     Authorization: Bearer gps_xxxxxxxx
 *     Content-Type: application/json
 *
 *     {"lat": 10.3157, "lng": 123.8854, "speed": 42.5, "heading": 90}
 *
 * or, after being offline, a batch of buffered fixes (oldest first, up to 100):
 *
 *     {"pings": [{"lat": 10.31, "lng": 123.88, "recorded_at": "2026-10-01T08:00:00+08:00"}, ...]}
 *
 * `speed` is in km/h, `heading` in degrees (0–359), and `recorded_at` an ISO 8601
 * time; all three are optional.
 *
 * A single ping may also carry the tracker's state, shown on the Trackers pages.
 * Every field is optional; while the GPS has no fix, send `"fix": false` and
 * leave out `lat` and `lng`:
 *
 *     {"fix": true, "lat": 10.3157, "lng": 123.8854, "satellites": 9, "hdop": 0.9,
 *      "battery": 76, "signal": -73, "network": "SMART LTE", "firmware": "1.0.0"}
 *
 * `battery` is the charge in percent, `signal` the mobile signal in dBm. Hardware
 * trackers report every 5 seconds; the limit is 60 requests a minute.
 */
class TrackingPingController extends Controller
{
    /**
     * Store the device's fixes.
     */
    public function __invoke(Request $request, RecordVehicleLocations $recordVehicleLocations, UpdateTrackerStatus $updateTrackerStatus): JsonResponse
    {
        /** @var GpsDevice $device */
        $device = $request->attributes->get('gpsDevice');
        $single = ! $request->has('pings');

        try {
            $validated = $request->validate($single ? [...$this->pingRules(''), ...$this->statusRules()] : [
                'pings' => ['required', 'array', 'min:1', 'max:100'],
                ...$this->pingRules('pings.*.'),
            ]);
        } catch (ValidationException $exception) {
            $this->log($request, $device, 422, received: 0, stored: 0, error: $exception->validator->errors()->first());

            throw $exception;
        }

        if ($single) {
            // A position sent with "fix": false is not a fix, and trackers that send a
            // position without saying whether it is one are reporting a fix.
            $hasFix = array_key_exists('fix', $validated) ? (bool) $validated['fix'] : isset($validated['lat'], $validated['lng']);
            $validated['fix'] = $hasFix && isset($validated['lat'], $validated['lng']);

            if (! $validated['fix']) {
                unset($validated['lat'], $validated['lng']);
            }
        }

        $pings = $single ? ($validated['fix'] ? [$validated] : []) : $validated['pings'];

        $stored = $recordVehicleLocations->handle($device, $pings);

        if ($single) {
            $updateTrackerStatus->handle($device, collect($validated)->only(['fix', 'satellites', 'hdop', 'battery', 'signal', 'network', 'firmware'])->all());
        }

        $this->log($request, $device, 202, received: count($pings), stored: $stored, latest: $single ? $validated : (end($pings) ?: null));

        return response()->json([
            'received' => count($pings),
            'stored' => $stored,
            'tracking' => $stored > 0,
        ], 202);
    }

    /**
     * Keep a short record of the request for the GPS test page.
     *
     * @param  array<string, mixed>|null  $latest
     */
    protected function log(Request $request, GpsDevice $device, int $status, int $received, int $stored, ?string $error = null, ?array $latest = null): void
    {
        TrackerRequestLog::record($device, [
            'status' => $status,
            'received' => $received,
            'stored' => $stored,
            'error' => $error,
            'fix' => isset($latest['fix']) ? (bool) $latest['fix'] : (isset($latest['lat']) ? true : null),
            'lat' => isset($latest['lat']) ? (float) $latest['lat'] : null,
            'lng' => isset($latest['lng']) ? (float) $latest['lng'] : null,
            'satellites' => isset($latest['satellites']) ? (int) $latest['satellites'] : null,
            'battery' => isset($latest['battery']) ? (int) $latest['battery'] : null,
            'signal' => isset($latest['signal']) ? (int) $latest['signal'] : null,
            'ip' => $request->ip(),
            'agent' => $request->userAgent(),
        ]);
    }

    /**
     * The rules for one fix, with the given key prefix.
     *
     * @return array<string, array<int, string>>
     */
    protected function pingRules(string $prefix): array
    {
        // Without a GPS fix a tracker has no position to send.
        $required = $prefix === '' ? 'required_unless:fix,false' : 'required';

        return [
            $prefix.'lat' => [$required, 'numeric', 'between:-90,90'],
            $prefix.'lng' => [$required, 'numeric', 'between:-180,180'],
            $prefix.'speed' => ['nullable', 'numeric', 'between:0,400'],
            $prefix.'heading' => ['nullable', 'integer', 'between:0,359'],
            $prefix.'recorded_at' => ['nullable', 'date'],
        ];
    }

    /**
     * The rules for the tracker state a single ping may carry.
     *
     * @return array<string, array<int, string>>
     */
    protected function statusRules(): array
    {
        return [
            'fix' => ['sometimes', 'boolean'],
            'satellites' => ['nullable', 'integer', 'between:0,99'],
            'hdop' => ['nullable', 'numeric', 'between:0,99.99'],
            'battery' => ['nullable', 'integer', 'between:0,100'],
            'signal' => ['nullable', 'integer', 'between:-150,0'],
            'network' => ['nullable', 'string', 'max:40'],
            'firmware' => ['nullable', 'string', 'max:40'],
        ];
    }
}
