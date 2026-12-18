---
paths:
  - 'resources/views/pages/*/trackers/**'
---

# Trackers

## Tracker pickers are searchable radio lists, not flux:select
The panel asked (Dec 18, 2026) for search in both tracker dialogs: admin "Give tracker" (companies) and company "Assign to a vehicle" (own vehicles). Flux free has no searchable select, so each is a flux:input wire:model.live search over a scrollable radio list with a "Chosen: …" line that stays visible when the search hides the choice. Vehicle rows show year, name, plate number and city, because companies list several cars with the same name (two "Toyota Vios"). Keep new pickers in this pattern.
