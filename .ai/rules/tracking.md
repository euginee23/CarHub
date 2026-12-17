---
paths:
  - 'app/Actions/Tracking/**'
---

# Tracking

## Trip history only during an ongoing rental; live position always
ESP trackers POST to /api/v1/tracking/pings with "Authorization: Bearer <token>" (routes/api.php, AuthenticateGpsDevice, throttle:gps at 60/min per device). RecordVehicleLocations always keeps the tracker's latest position (last_latitude/longitude, last_fix_at) so admins and the owning company can see it live, but stores trip history (VehicleLocation) only while the vehicle has an Ongoing booking, as the rental terms promise; otherwise it returns 202 with stored 0. The terms page (section 8) says companies can see their own vehicles' position when not rented; keep it in step. Fixes are clamped between the handover time and now. VehicleLocation is MassPrunable after 30 days (model:prune runs daily). The tracking page (bookings.tracking) uses BookingPolicy::track: the renter only during the trip, the rental company and admins also after it. Rentals start and end only through StartRental and CompleteRental.

## Hardware trackers enroll themselves; admins give them out, companies fit them
The LilyGO firmware POSTs {imei, model, firmware} with header X-Enrollment-Key (config carhub.tracking.enrollment_key, env TRACKER_ENROLLMENT_KEY; empty closes enrollment) to /api/v1/trackers/enroll and gets its token (EnrollTracker, 201). A tracker that already holds a token gets 409, so knowing an IMEI cannot take one over; ResetTrackerPairing clears the token, the tracker's next ping gets 401 and it enrolls again, keeping its company and vehicle. Single pings also carry state: fix (false means no lat/lng), satellites, hdop, battery (%), signal (dBm), network, firmware, saved by UpdateTrackerStatus. A tracker is online if it reported within GpsDevice::ONLINE_SECONDS (60). gps_devices.vehicle_id and company_id are nullable and set null when the vehicle or company is deleted. Give trackers to verified companies and fit them to vehicles only through AssignTracker (toCompany clears the vehicle; toVehicle checks ownership and one tracker per vehicle). Pages: admin.trackers.index/show (admins, all trackers) and company.trackers.index/show (GpsDevicePolicy: the owning verified company). Both show <livewire:tracking.tracker-monitor :device="...">, which polls every 5s, draws the last position on trackingMap, and prints TrackerRequestLog (cache, 2 hours, 100 entries) as a terminal. ConnectGpsDevice (token pairing from the vehicle page) refuses vehicles carrying an enrolled tracker.

## One live map component
Show tracking with <livewire:tracking.live-map :booking="..."> (add :compact="true" on booking pages). Don't copy the map logic. It polls every 10s and dispatches `tracking-updated` tagged with the booking reference, so several maps can share a page. For local testing without an ESP, run `php artisan tracking:simulate <booking reference>`. It refuses in production, works only on Ongoing bookings, and feeds RecordVehicleLocations like a real device.

## GPS test page
/test-track-gps-map (route tracking.test, pages::admin.tracking-test) is for admins only, and only when config carhub.tracking.test_page is on (off in production; TRACKING_TEST_PAGE overrides). It pairs a tracker with any vehicle, shows the endpoint for the current host, sends positions from a phone or browser through the real API (resources/js/gps-sender.js), and lists recent requests from TrackerRequestLog (cache, 2 hours). The privacy rule still applies there, so use StartDemoTrip and EndDemoTrip (dev-only, no notifications, trip count unchanged) to put a vehicle on a rental for testing.

## Tracker fixes also drive the travel-area check
During an Ongoing rental, RecordVehicleLocations keeps booking.farthest_km (straight-line from the vehicle's pickup pin) and sets left_area_at the first time it passes Booking::allowedReachKm(). It notifies the renter and the company once (VehicleLeftTravelArea). Vehicles without travel_radius_km are never flagged. SafetyAlerts fall back to the tracker's last position when the renter's phone gives none.

## Companies request trackers; approving a request gives nothing out
Added Dec 18, 2026 at the panel's request ("company GPS request to admin"). A verified company asks on company/trackers through RequestTrackers (quantity ≥ vehicles named, only its own vehicles kept, one Pending request at a time, cancel() while Pending). Admins approve or decline on admin/trackers through AnswerTrackerRequest (decline needs a reason); both sides are notified (TrackersRequested, TrackerRequestAnswered, presented in NotificationPresenter). Approval is only a promise: trackers still reach the company only through AssignTracker::toCompany. Don't auto-assign on approval without asking.
