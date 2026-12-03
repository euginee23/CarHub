---
paths:
  - 'app/**'
---

# App

## Run `composer test` before pushing: CI also runs PHPStan level 7
GitHub Actions runs `composer ci:check`, which runs `composer test`: config:clear, `pint --test`, `phpstan analyse` (level 7, paths app/ config/ database/ routes/) and the full Pest suite. Passing tests are not enough; on 2026-12-03 two pushes failed CI on PHPStan alone. In whereHas closures typed `Builder` without generics, Larastan resolves `Builder<Model>`, so model scopes like ->listed() are "undefined"; prefer `->whereIn('vehicle_id', Vehicle::listed()->select('id'))`. When methods return array shapes from match/ternary arms, build each arm through one typed factory (see NotificationPresenter::entry()) rather than mixing spreads and literals.
