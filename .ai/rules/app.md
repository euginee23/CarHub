---
paths:
  - 'app/**'
---

# App

## Run `composer test` before pushing: CI also runs PHPStan level 7
GitHub Actions runs `composer ci:check`, which runs `composer test`: config:clear, `pint --test`, `phpstan analyse` (level 7, paths app/ config/ database/ routes/) and the full Pest suite. Passing tests are not enough; on 2026-12-03 two pushes failed CI on PHPStan alone. In whereHas closures typed `Builder` without generics, Larastan resolves `Builder<Model>`, so model scopes like ->listed() are "undefined"; prefer `->whereIn('vehicle_id', Vehicle::listed()->select('id'))`. When methods return array shapes from match/ternary arms, build each arm through one typed factory (see NotificationPresenter::entry()) rather than mixing spreads and literals.

## CarHub runs on Philippine time (Asia/Manila), not UTC
Since Dec 4, 2026, `config('app.timezone')` defaults to Asia/Manila (APP_TIMEZONE). People type pickup and return times as local wall-clock times. On UTC, every "now" check was 8 hours off: a company at 2:40 PM could not release a 9:00 AM pickup ("can be released from 7:00 AM"). The 2026_12_04_150335 migration moved every time CarHub recorded itself forward 8 hours and left `bookings.pickup_at`/`return_at` alone. Times from outside with an offset (GPS trackers send UTC) must be moved onto the app clock with `->setTimezone(now()->getTimezone())` before a query-builder insert, because those write the Carbon's own wall-clock time. Never switch back to UTC without a matching data migration.
