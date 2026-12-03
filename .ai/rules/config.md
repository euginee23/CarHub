---
paths:
  - config/demo.php
---

# Config

## Vehicle listings live in the database, not config/demo.php
config/demo.php now only holds marketing copy (faqs). Vehicles come from the vehicles table (Vehicle::listed()). Sample data is Database\Seeders\VehicleSeeder, and tests that need the catalogue seed it with $this->seed(VehicleSeeder::class). Only status=listed vehicles may appear publicly; the show route 404s for anything else.

## Home page figures and testimonials are live data, never config
config/demo.php only holds the FAQs now; the fake testimonials were removed. The home page's trust strip, the demand panel in the rental-company section, and testimonials all come from App\Services\Reports\MarketplaceHighlights (listed vehicles, real reviews with rating >= 4, bookings, stored forecasts). A section with no data yet is hidden rather than filled with sample copy. Don't put invented numbers or quotes back on public pages.
