---
paths:
  - 'database/seeders/**'
---

# Seeders

## Any new environment must run RentalTermsSeeder
Checkout needs a published TermsVersion. With none, step 1 shows "Rental terms are being updated. Please check back shortly." and approved bookings can't move on. There is no admin screen for terms. They come only from RentalTermsSeeder, which reads resources/markdown/rental-terms.md and does nothing when version 2026.1 already exists. Production is never db:seed'ed, because DatabaseSeeder makes demo users and vehicles. So run `php artisan db:seed --class=RentalTermsSeeder --force` on every new environment. Production had no terms until Dec 4, 2026. To publish revised terms, add a new version; don't edit the 2026.1 row, because accepted bookings point at it.
