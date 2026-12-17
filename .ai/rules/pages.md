---
paths:
  - 'resources/views/pages/**'
---

# Pages

## Put Livewire page form state and rules in app/Livewire/Forms
Page components are single-file (⚡*.blade.php) and PHPStan only analyses app/. Keep a form's fields and validation rules in a Livewire Form object (app/Livewire/Forms/*Form.php, e.g. VehicleForm) rather than a trait that only an SFC uses — otherwise larastan fails with trait.unused. Bind inputs as wire:model="form.field", and write test assertions against "form.field".

## Give nested Livewire forms a fixed wire:key when the page refreshes on their events
A page that re-renders on a child's event (e.g. settings/identity on `identity-documents-updated`) re-mounted its un-keyed child components on that refresh, wiping their state (the "ID uploaded, now scan a second" notice flashed and vanished) and breaking Alpine if the user acted mid-refresh. Always render such children with a fixed key, e.g. `<livewire:identity.id-documents wire:key="renter-id-documents" />`.

## Renter and company lists are cards on phones, tables from sm up
The panel tests on phones (Dec 18, 2026: "ang text manglapas"). A flux:table on a phone shows two columns and hides the rest behind a sideways scroll, so pages renters and companies use (renter payments, company history, company vehicles) render a `space-y-3 sm:hidden` card list plus the table in `hidden sm:block`, with one <flux:pagination> below both. Grid children holding wide content need min-w-0 (x-dashboard.panel has it), or they widen the whole page. x-dashboard.stat sizes its number with container queries; don't put it in a shrink-wrapped flex row. Check at 360/390px with Playwright, comparing scrollWidth to the device width.
