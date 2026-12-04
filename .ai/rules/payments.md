---
paths:
  - 'app/Actions/Payments/**'
---

# Payments

## Payments are validated against the gateway, never the request
Payment outcomes are only decided by ValidatePayment, which re-fetches the checkout from the gateway (PaymentGateway::retrieveCheckout) and checks the amount in centavos, PHP currency, and booking reference before confirming. Webhook bodies and return redirects are just triggers. ValidatePayment is idempotent and is called from the PayMongo webhook, the return page, and the bookings:expire-stale sweep. The driver is config carhub.payments.driver (PAYMENT_DRIVER): "paymongo" or "simulated", and simulated is refused in production. Only report CheckoutResult::failed when the checkout can never be paid; a declined card inside an open PayMongo checkout can still be retried. Money that arrives after a booking expired becomes PaymentStatus::RefundDue, not a confirmation.

## Methods are chosen on PayMongo; abandoned checkouts go through AbandonPayment
The renter picks how to pay on PayMongo's hosted page. CarHub offers PaymentMethod::enabled() (services.paymongo.methods from PAYMONGO_METHODS, PayMongo names, default qrph), so payments.method is null until paid and ValidatePayment fills it from the gateway's CheckoutResult::method. Display it with Payment::methodLabel(). Never just mark a pending payment Expired: use AbandonPayment, which also expires the checkout at PayMongo (StartPayment, CancelBooking, ExpireStaleBookings, the payments.cancel page, and sibling checkouts once a booking is confirmed). ValidatePayment re-checks Expired payments too (Payment::canStillSettle), so money paid into an abandoned checkout confirms a booking still awaiting payment, or becomes RefundDue, and is never lost. Set up a PayMongo account with `php artisan paymongo:check` and `paymongo:webhook --create`.

## CarHub holds company payouts until the renter confirms they have the car
This is a product decision from Dec 2026, made to stop scams. A paid booking's company share (`subtotal`) is held by CarHub, and `Booking::payoutStatus()` reports where it stands: Held, then Ready, then Released. The renter confirms they have the vehicle only through `ConfirmVehicleReceived`, which needs `BookingPolicy::confirmReceipt`: the renter's own booking, Ongoing or Completed, after the company has recorded the handover. An administrator then records the transfer through `ReleasePayout` on admin/payouts. The money itself is sent outside CarHub, because PayMongo has no disbursements here. Never release automatically on completion, never let the company's handover count as the renter's confirmation, and don't add an admin override without asking the product owner. Only `Booking::PAID` statuses (Confirmed, Ongoing, Completed) have a payout, since only `ValidatePayment` confirms a booking.

## Held payouts get a locked Release button and "Remind renter", never an override
On Dec 4, 2026 the product owner was offered an admin override and turned it down: payouts are released only after the renter confirms. On admin/payouts and the admin booking page, Held rows show a disabled "Release payment" button with "Unlocks when the renter confirms", plus "Remind renter" (RemindRenterToConfirmPickup, which sends the VehicleReceiptReminder notification) once the company has recorded the handover. The company side must never show a paid booking as money it already has. It shows "Held by CarHub" (x-booking.payout, the bookings list badge, and the dashboard's held/released totals) until ReleasePayout runs.
