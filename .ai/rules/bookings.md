---
paths:
  - 'app/Actions/Bookings/**'
---

# Bookings

## Change booking status only through TransitionBooking
Every booking status change goes through App\Actions\Bookings\TransitionBooking::handle(). It enforces BookingStatus::canTransitionTo(), writes the BookingStatusChange audit row, and notifies the other party. Never set status directly: it is not mass-assignable, so update(['status' => ...]) silently does nothing (in tests, use forceFill or the factory's status() state). Only BookingStatus::holding() statuses (Approved, AwaitingPayment, Confirmed, Ongoing) block a vehicle; Requested does not.

## Late pickup: approved checkouts stay open until the return time
Product decision (Nov 2026): once a request is approved, the renter may finish checkout after the pickup time and pick the car up late. ExpireStaleBookings expires Approved bookings only when return_at passes. SignRentalContract refuses signing only once return_at has passed, and caps payment_due_at at return_at, not pickup_at. Requested bookings still expire at pickup_at, because the rental company must answer before pickup (ApproveBooking refuses after it, and the company dashboard counts down to it). Don't reintroduce pickup-time deadlines for Approved or AwaitingPayment.

## Booking subtotal includes the out-of-area fee; excess distance is paid outside CarHub
Booking::subtotal is the company's share: rent + out_of_area_fee (the destination beyond the vehicle's travel_radius_km, charged per km there and back). Show the rent with rentSubtotal(), not subtotal. Going past the paid reach during the trip (GPS farthest_km beyond allowedReachKm(), with carhub.travel.gps_tolerance_km of leeway) sets excess_distance_fee at CompleteRental. The renter pays it to the company at return, because CarHub only collects up front. The company records it with SettleExcessDistanceFee.

## Renters cancel through booking.cancel, and CancelBooking checks the gateway first
Renters can cancel for free while a booking is Requested, Approved or AwaitingPayment (Booking::isCancellableByRenter). The button and modal are one Livewire component, booking.cancel (resources/views/components/booking/⚡cancel.blade.php). It is shown on both the checkout page sidebar and the trip page, because approval notifications send renters straight to checkout. Before CancelBooking cancels, it runs ValidatePayment on each pending checkout. A renter who paid moments ago, before the webhook landed, keeps a Confirmed booking and sees an error instead of losing the car to a RefundDue. Don't remove that check. Cancelling after payment is not built yet. The terms promise "free up to 24 hours before pickup, first day forfeited inside 24 hours", which would need partial refunds, so ask the product owner first.
