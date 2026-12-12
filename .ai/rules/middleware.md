---
paths:
  - 'app/Http/Middleware/**'
---

# Middleware

## Renters are blocked until two IDs are approved
EnsureRenterIsVerified (alias identity.verified) sends renters without User::hasVerifiedIdentity() (two approved IDs of different types) to identity.edit; registration lands renters there too. Admins see each renter's IdentityStatus (NotUploaded, Pending, Approved) on admin.users; compute it with IdentityStatus::fromCounts() or User::withIdentityStatus() rather than re-deriving the thresholds.

## The renter profile gates new bookings, not the renting area
EnsureRenterIsVerified (identity.verified) only checks hasVerifiedIdentity(). Do not switch it to isReadyToRent(): renters who signed up before the profile existed (all of production's on 2026-12-12) would be locked out of their trips, checkout and the PayMongo return page. The profile (address, birthdate, emergency contact) is enforced in CreateBookingRequest and in the booking panel, and the renter dashboard prompts for it.
