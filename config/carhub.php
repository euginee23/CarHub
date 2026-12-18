<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pricing
    |--------------------------------------------------------------------------
    |
    | The platform service fee charged on top of the rental company's rental subtotal,
    | expressed as a fraction (0.15 = 15%).
    |
    */

    'service_fee_rate' => 0.15,

    /*
    |--------------------------------------------------------------------------
    | Email codes
    |--------------------------------------------------------------------------
    |
    | When on, new accounts confirm their email with a six-digit code, and logging
    | in on a device CarHub does not know asks for a code sent to the account's
    | email. Leave it off until real mail (e.g. Gmail SMTP) is configured: with
    | MAIL_MAILER=log nobody would receive the codes.
    |
    */

    'auth' => [
        'email_codes' => (bool) env('AUTH_EMAIL_CODES', false),
        'code_minutes' => 10,
        'resend_seconds' => 60,
        'trusted_device_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduling
    |--------------------------------------------------------------------------
    |
    | How far ahead renters can book, and the shortest and longest rental.
    | Rentals are charged per started 24-hour period. Pickups and returns are
    | offered on the half hour between handover_from and handover_until.
    |
    */

    'booking' => [
        'min_lead_hours' => 2,
        'max_advance_days' => 90,
        'min_rental_hours' => 24,
        'max_rental_days' => 30,
        'handover_from' => '06:00',
        'handover_until' => '21:00',
    ],

    /*
    |--------------------------------------------------------------------------
    | Travel area
    |--------------------------------------------------------------------------
    |
    | Rental companies may set a free travel area around the pickup point. A
    | destination beyond it costs the company's rate per kilometre, both ways,
    | added to the price. GPS positions get some leeway before the vehicle counts
    | as having left the agreed area, since trackers drift and roads wind.
    |
    */

    'travel' => [
        'gps_tolerance_km' => (float) env('TRAVEL_GPS_TOLERANCE_KM', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Discovery
    |--------------------------------------------------------------------------
    |
    | Distance options for GPS search, in kilometres, and how many vehicles a
    | renter can line up side by side on the comparison page.
    |
    */

    'search_radii' => [5, 10, 25, 50],

    'compare_limit' => 3,

    /*
    |--------------------------------------------------------------------------
    | Payments
    |--------------------------------------------------------------------------
    |
    | `driver` picks the payment gateway: "paymongo" charges through PayMongo
    | (keys live in config/services.php), while "simulated" shows a local test
    | checkout so the flow can be demoed without keys. Simulated payments are
    | refused in production. Renters must pay within `window_hours` of signing
    | the contract, or the booking expires and the vehicle is released.
    |
    */

    'payments' => [
        'driver' => env('PAYMENT_DRIVER', 'simulated'),
        'window_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Handover
    |--------------------------------------------------------------------------
    |
    | How early before pickup time the rental company may release the vehicle, and how
    | late a return can be before it counts as late, both in minutes.
    |
    */

    'handover' => [
        'early_release_minutes' => 120,
        'late_grace_minutes' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tracking
    |--------------------------------------------------------------------------
    |
    | `test_page` turns on the admin GPS test page at /test-track-gps-map, for
    | pairing an ESP or phone with a vehicle and watching it on the map. It is
    | on outside production unless TRACKING_TEST_PAGE says otherwise.
    |
    | `enrollment_key` is the shared secret built into the tracker firmware. A
    | tracker sends it once to /api/v1/trackers/enroll to get its own token.
    | Without a key, enrollment is closed.
    |
    */

    'tracking' => [
        'test_page' => (bool) env('TRACKING_TEST_PAGE', env('APP_ENV') !== 'production'),
        'enrollment_key' => env('TRACKER_ENROLLMENT_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Demand forecasting
    |--------------------------------------------------------------------------
    |
    | `php artisan demand:forecast` (weekly) trains an LSTM per body type in
    | ml/forecast.py on `history_days` of booking requests and predicts the next
    | `horizon` days. Body types with less than `min_history_days` of history,
    | or any run where Python is unavailable, use the seasonal fallback.
    |
    */

    'forecasting' => [
        'python' => env('FORECAST_PYTHON') ?: base_path('ml/.venv/bin/python'),
        'script' => base_path('ml/forecast.py'),
        'history_days' => 365,
        'min_history_days' => 90,
        'lookback' => 28,
        'horizon' => 30,
        'timeout' => 900,
    ],

    /*
    |--------------------------------------------------------------------------
    | Assistant
    |--------------------------------------------------------------------------
    |
    | The chat assistant on every page answers with Claude (the API key lives
    | in config/services.php). `model` and `effort` trade answer quality for
    | cost. Each visitor may send `messages_per_hour` messages; the model sees
    | the last `history_messages` chat messages and may look things up at most
    | `max_tool_rounds` times per reply.
    |
    */

    'assistant' => [
        'model' => env('ASSISTANT_MODEL', 'claude-opus-5-5'),
        'effort' => env('ASSISTANT_EFFORT', 'low'),
        'max_tokens' => 4096,
        'max_tool_rounds' => 5,
        'history_messages' => 12,
        'max_message_length' => 500,
        'messages_per_hour' => 30,
    ],

];
