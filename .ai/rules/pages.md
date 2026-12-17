---
paths:
  - 'resources/views/pages/**'
---

# Pages

## Put Livewire page form state and rules in app/Livewire/Forms
Page components are single-file (⚡*.blade.php) and PHPStan only analyses app/. Keep a form's fields and validation rules in a Livewire Form object (app/Livewire/Forms/*Form.php, e.g. VehicleForm) rather than a trait that only an SFC uses — otherwise larastan fails with trait.unused. Bind inputs as wire:model="form.field", and write test assertions against "form.field".

## Give nested Livewire forms a fixed wire:key when the page refreshes on their events
A page that re-renders on a child's event (e.g. settings/identity on `identity-documents-updated`) re-mounted its un-keyed child components on that refresh, wiping their state (the "ID uploaded, now scan a second" notice flashed and vanished) and breaking Alpine if the user acted mid-refresh. Always render such children with a fixed key, e.g. `<livewire:identity.id-documents wire:key="renter-id-documents" />`.
