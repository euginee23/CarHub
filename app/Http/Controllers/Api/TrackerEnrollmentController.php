<?php

namespace App\Http\Controllers\Api;

use App\Actions\Tracking\EnrollTracker;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lets a hardware tracker sign itself up the first time it gets online, so it
 * appears on the admin Trackers page ready to be given to a rental company.
 *
 *     POST /api/v1/trackers/enroll
 *     X-Enrollment-Key: <TRACKER_ENROLLMENT_KEY>
 *     Content-Type: application/json
 *
 *     {"imei": "860000000000000", "model": "A7670G", "firmware": "1.0.0"}
 *
 * Answers 201 with {"token": "gps_..."} for the tracker to keep and send as its
 * bearer token to /api/v1/tracking/pings. A tracker that already has a token gets
 * 409 until an admin resets its pairing; one whose token stops working (401 on a
 * ping) should enroll again.
 */
class TrackerEnrollmentController extends Controller
{
    /**
     * Enroll the tracker and hand it its token.
     */
    public function __invoke(Request $request, EnrollTracker $enrollTracker): JsonResponse
    {
        $key = config('carhub.tracking.enrollment_key');

        if (! is_string($key) || $key === '' || ! hash_equals($key, (string) $request->header('X-Enrollment-Key'))) {
            return response()->json(['message' => 'Unknown or missing enrollment key.'], 401);
        }

        $validated = $request->validate([
            'imei' => ['required', 'string', 'regex:/^\d{14,17}$/'],
            'model' => ['nullable', 'string', 'max:40'],
            'firmware' => ['nullable', 'string', 'max:40'],
        ]);

        $token = $enrollTracker->handle($validated['imei'], $validated['model'] ?? null, $validated['firmware'] ?? null);

        if ($token === null) {
            return response()->json(['message' => 'This tracker is already enrolled. An admin can reset its pairing on the Trackers page to let it enroll again.'], 409);
        }

        return response()->json(['token' => $token], 201);
    }
}
