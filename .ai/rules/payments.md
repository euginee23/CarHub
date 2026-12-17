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
This is a product decision from Dec 2026, made to stop scams. A paid booking's company share (`subtotal`) is held by CarHub, and `Booking::payoutStatus()` reports where it stands: Held, then Ready, then Released. The renter confirms they have the vehicle only through `ConfirmVehicleReceived`, which needs `BookingPolicy::confirmReceipt`: the renter's own booking, in any `Booking::PAID` status, not confirmed already. The renter does not have to wait for the company to record the handover. A locked button confused renters whose company never pressed "Release vehicle" (Dec 4, 2026), and a dishonest company could fake that record anyway. The button's own warning ("only press this once the car and its keys are in your hands") is the safeguard. An administrator then records the transfer through `ReleasePayout` on admin/payouts. The money itself is sent outside CarHub, because PayMongo has no disbursements here. Never release automatically on completion, never let the company's handover count as the renter's confirmation, and don't add an admin override without asking the product owner. Only `Booking::PAID` statuses (Confirmed, Ongoing, Completed) have a payout, since only `ValidatePayment` confirms a booking.

## Held payouts get a locked Release button and "Remind renter", never an override
On Dec 4, 2026 the product owner was offered an admin override and turned it down: payouts are released only after the renter confirms. On admin/payouts and the admin booking page, Held rows show a disabled "Release payment" button with "Unlocks when the renter confirms", plus "Remind renter" (RemindRenterToConfirmPickup, which sends the VehicleReceiptReminder notification) once `Booking::awaitingRenterConfirmation()` is true: the handover is recorded or the pickup time has passed. The company side must never show a paid booking as money it already has. It shows "Held by CarHub" (x-booking.payout, the bookings list badge, and the dashboard's held/released totals) until ReleasePayout runs.

## Disputes: renters request refunds, admins refund or decline; refunds are manual
These were added on Dec 4, 2026, at the tester's request.
- **The renter's request:** while CarHub holds the payment and the renter has not confirmed having the car (payout Held only, since Dec 14, 2026), the renter can ask once for a refund from the trip page ("I don't have the car / something's wrong"). This runs RequestRefund, which sets `refund_requested_at`. The payout becomes `PayoutStatus::Disputed`. ReleasePayout refuses it, and the renter's confirm button is hidden.
- **The admin's decision:** on admin/payouts, the admin either refunds (RefundRenter) or declines with a note (DeclineRefundRequest, which sends the payout back to Held).
- **RefundRenter:** it works from Held or Disputed (never after the renter confirmed), needs a written reason, and sets `refunded_at` (PayoutStatus::Refunded). It moves the paid Payment to RefundDue, cancels the booking only if it is still Confirmed (Ongoing cannot be cancelled), and notifies both sides. A refund cannot happen after a release, nor a release after a refund.
- **The money itself:** the admin sends it to the account the renter gave (GCash, Maya or bank), then "Send refund" records the reference through RecordRefundSent, which also runs MarkPaymentRefunded.
- **Not built yet:** partial refunds and PayMongo refund API calls. Ask the product owner before adding either.

## No refunds once the renter confirms they have the car
Client decision (Dec 14, 2026): once renter_confirmed_pickup_at is set the booking can no longer be refunded. RequestRefund, the requestRefund policy (Held only) and RefundRenter (Held or Disputed only) all enforce it; the trip page warns before confirming. Refunds and payouts are sent by hand: the renter gives a GCash/Maya/bank account (TransferAccount, stored as refund_* on bookings) when asking, and the admin records the transfer reference with RecordRefundSent, which notifies the renter (RefundSent). ReleasePayout requires the company's payout account (payout_* on users, set on company.payouts) and a reference, and snapshots it into payout_destination.

## Refunds live on admin/refunds, are always full, and carry a RefundRequestType
Since Dec 16, 2026 (the client's request), a renter who paid but has an emergency before getting the car can ask for a refund.

**What the renter gives.** `RequestRefund` takes a `RefundRequestType`: Emergency, CarNotReceived, WrongOrBrokenCar or Other. It is stored as `bookings.refund_request_type`; older requests are null and display as Other. The renter also gives a GCash, Maya or bank account.

**Where the admin handles refunds.** Everything happens on the admin Refunds page (`pages::admin.refunds`), which has the tabs To decide, To send, Sent and Declined:
- the refund, decline and send-refund dialogs;
- `startRefund`/`refund`, `startDecline`/`declineRefund` and `startSendRefund`/`sendRefund`.

Admin/payouts handles payouts only, and its refund buttons link to the Refunds page. To refund a booking nobody asked about, link to `?refund=<reference>`; only Held bookings get the button.

**Amounts.** Refunds are always the full total, service fee included; the user decided this on Dec 16, 2026. Don't add partial refunds without asking.

## Manual QR mode: an admin confirms payments, still through ValidatePayment
Client decision, Dec 17, 2026: PayMongo gives CarHub test keys only (live keys need DTI/BIR papers), so an admin can switch payments to manual QR in System settings (settings/system, PaymentSettings, stored in the settings table). This is the only case where an admin, not a gateway, decides a payment.
- Flow: the renter scans the admin's uploaded QR, then sends the receipt reference and a screenshot (SubmitManualPayment, provider "manual"). An admin then runs ApproveManualPayment, which sets reviewed_at so ManualGateway reports the payment paid and ValidatePayment confirms the booking. RejectManualPayment fails it with the reason, and a passed deadline gets GRACE_HOURS more.
- Under review means Payment::awaitingReview(): manual + Pending. While a payment is under review, ExpireStaleBookings skips the booking, the renter can't cancel (isCancellableByRenter), StartPayment refuses a PayMongo checkout, and payments.cancel leaves the payment alone.
- PayMongo stays configured: switching back only changes which flow new payments use. Never confirm a manual payment except through ValidatePayment.
