<?php

use App\Enums\VehicleStatus;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('My vehicles')] class extends Component {
    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    /**
     * How many of the company's vehicles are in each status, before searching.
     *
     * @return array{total: int, listed: int, unlisted: int, draft: int}
     */
    #[Computed]
    public function counts(): array
    {
        $byStatus = Auth::user()->vehicles()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'total' => (int) $byStatus->sum(),
            'listed' => (int) ($byStatus[VehicleStatus::Listed->value] ?? 0),
            'unlisted' => (int) ($byStatus[VehicleStatus::Unlisted->value] ?? 0),
            'draft' => (int) ($byStatus[VehicleStatus::Draft->value] ?? 0),
        ];
    }

    /**
     * The signed-in rental company's vehicles matching the search, newest first.
     *
     * @return Collection<int, Vehicle>
     */
    #[Computed]
    public function vehicles(): Collection
    {
        return Auth::user()->vehicles()
            ->with(['coverPhoto', 'latestRegistration'])
            ->when(VehicleStatus::tryFrom($this->status), fn (Builder $query, VehicleStatus $status) => $query->where('status', $status))
            ->when(filled($this->search), function (Builder $query): void {
                foreach (Str::of($this->search)->squish()->explode(' ')->filter() as $word) {
                    $query->where(fn (Builder $query) => $query
                        ->where('brand', 'like', '%'.$word.'%')
                        ->orWhere('model', 'like', '%'.$word.'%')
                        ->orWhere('type', 'like', '%'.$word.'%')
                        ->orWhere('location', 'like', '%'.$word.'%')
                        ->orWhere('plate_number', 'like', '%'.$word.'%')
                        ->orWhere('year', 'like', '%'.$word.'%'));
                }
            })
            ->latest()
            ->get();
    }
}; ?>

<div>
    <x-app.page-header :title="__('My vehicles')" :description="__('Manage your listings, rates, and photos.')">
        <x-slot:actions>
            <flux:button :href="route('company.vehicles.create')" variant="primary" icon="plus" wire:navigate>{{ __('List a vehicle') }}</flux:button>
        </x-slot:actions>
    </x-app.page-header>

    <x-app.content class="space-y-6">
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-test="vehicle-counts">
            <x-dashboard.stat :label="__('Total vehicles')" :value="number_format($this->counts['total'])" :hint="__('Every car you have added')" />
            <x-dashboard.stat :label="__('Listed')" :value="number_format($this->counts['listed'])" :hint="__('Renters can find and book these')" />
            <x-dashboard.stat :label="__('Unlisted')" :value="number_format($this->counts['unlisted'])" :hint="__('Hidden from renters')" />
            <x-dashboard.stat :label="__('Drafts')" :value="number_format($this->counts['draft'])" :hint="__('Not finished yet')" />
        </div>

        @if ($this->counts['total'] === 0)
            <flux:card class="text-center">
                <flux:heading>{{ __('No vehicles yet') }}</flux:heading>
                <flux:text class="mt-2">{{ __('List your first vehicle to start receiving booking requests.') }}</flux:text>
            </flux:card>
        @else
            <div class="grid gap-4 sm:grid-cols-[1fr_12rem]">
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, plate, or city')" clearable data-test="company-vehicle-search" />
                <flux:select wire:model.live="status">
                    <flux:select.option value="">{{ __('Any status') }}</flux:select.option>
                    @foreach (VehicleStatus::cases() as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <p class="text-sm text-zinc-600" data-test="vehicle-results-count">
                {{ trans_choice('{0} No vehicles match your search.|{1} Showing :count of :total vehicles|[2,*] Showing :count of :total vehicles', $this->vehicles->count(), ['count' => $this->vehicles->count(), 'total' => $this->counts['total']]) }}
            </p>

            @if ($this->vehicles->isNotEmpty())
                {{-- Phones: one card per vehicle. --}}
                <div class="space-y-3 sm:hidden">
                    @foreach ($this->vehicles as $vehicle)
                        @php($registration = $vehicle->registrationStatus())
                        <a wire:key="vehicle-card-{{ $vehicle->id }}" href="{{ route('company.vehicles.edit', $vehicle) }}" wire:navigate class="flex gap-3 rounded-2xl border border-zinc-200 bg-white p-3" data-test="vehicle-card">
                            <x-marketing.vehicle-image :vehicle="$vehicle" :caption="false" class="aspect-[4/3] !w-24 shrink-0 rounded-lg" />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-start justify-between gap-2">
                                    <p class="min-w-0 truncate font-semibold text-zinc-900">{{ $vehicle->name }}</p>
                                    <p class="shrink-0 text-sm font-bold tabular-nums text-zinc-900">&#8369;{{ number_format($vehicle->price_per_day) }}<span class="text-xs font-normal text-zinc-500">/{{ __('day') }}</span></p>
                                </div>
                                <p class="truncate text-xs text-zinc-500">
                                    {{ $vehicle->year }} &middot; {{ $vehicle->type->label() }}@if ($vehicle->plate_number) &middot; <span class="font-mono">{{ $vehicle->plate_number }}</span>@endif
                                </p>
                                <p class="truncate text-xs text-zinc-500">{{ $vehicle->location }}</p>
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    <flux:badge size="sm" :color="$vehicle->status->color()">{{ $vehicle->status->label() }}</flux:badge>
                                    <flux:badge size="sm" :color="$registration->color()">{{ $registration->label() }}</flux:badge>
                                </div>
                            </div>
                        </a>
                    @endforeach
                </div>

                {{-- Tablets and up: the full table. --}}
                <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:block sm:px-6">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                            <flux:table.column>{{ __('Daily rate') }}</flux:table.column>
                            <flux:table.column>{{ __('Location') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($this->vehicles as $vehicle)
                                <flux:table.row :key="$vehicle->id">
                                    <flux:table.cell>
                                        <div class="flex items-center gap-3">
                                            <x-marketing.vehicle-image :vehicle="$vehicle" :caption="false" class="aspect-[4/3] !w-16 rounded-md" />
                                            <div>
                                                <div class="font-medium text-zinc-900">{{ $vehicle->name }}</div>
                                                <div class="text-xs text-zinc-500">
                                                    {{ $vehicle->year }} &middot; {{ $vehicle->type->label() }}
                                                    @if ($vehicle->plate_number)
                                                        &middot; <span class="font-mono">{{ $vehicle->plate_number }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell>&#8369;{{ number_format($vehicle->price_per_day) }}</flux:table.cell>
                                    <flux:table.cell>{{ $vehicle->location }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$vehicle->status->color()">{{ $vehicle->status->label() }}</flux:badge>
                                        @php($registration = $vehicle->registrationStatus())
                                        <div class="mt-1">
                                            <flux:badge size="sm" :color="$registration->color()" data-test="vehicle-registration-status">{{ $registration->label() }}</flux:badge>
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" :href="route('company.vehicles.edit', $vehicle)" wire:navigate>{{ __('Edit') }}</flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        @endif
    </x-app.content>
</div>
