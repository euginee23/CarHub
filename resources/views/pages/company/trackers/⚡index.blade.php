<?php

use App\Actions\Tracking\AssignTracker;
use App\Models\GpsDevice;
use App\Models\User;
use App\Models\Vehicle;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Your trackers')] class extends Component {
    public ?int $assigningId = null;

    public string $vehicleId = '';

    /**
     * The trackers CarHub gave this company, newest first.
     *
     * @return Collection<int, GpsDevice>
     */
    #[Computed]
    public function trackers(): Collection
    {
        return $this->company()->trackers()->with('vehicle')->latest()->latest('id')->get();
    }

    /**
     * The company's vehicles that can take a tracker: those without one, plus the
     * vehicle the tracker being assigned is already fitted to.
     *
     * @return Collection<int, Vehicle>
     */
    #[Computed]
    public function vehicles(): Collection
    {
        return $this->company()->vehicles()
            ->where(fn ($query) => $query->whereDoesntHave('gpsDevice')
                ->when($this->assigningId, fn ($query, int $trackerId) => $query->orWhereHas('gpsDevice', fn ($query) => $query->whereKey($trackerId))))
            ->orderBy('brand')
            ->orderBy('model')
            ->get();
    }

    /**
     * Open the dialog for fitting a tracker to a vehicle.
     */
    public function startAssigning(int $trackerId): void
    {
        $tracker = $this->ownTracker($trackerId);

        $this->assigningId = $tracker->id;
        $this->vehicleId = (string) ($tracker->vehicle_id ?? '');
        $this->resetValidation();
        unset($this->vehicles);

        Flux::modal('assign-vehicle')->show();
    }

    /**
     * Fit the tracker open in the dialog to the chosen vehicle.
     */
    public function assignToVehicle(AssignTracker $assignTracker): void
    {
        $this->validate(['vehicleId' => ['required', 'integer']], ['vehicleId.required' => __('Choose a vehicle.')]);

        $tracker = $this->ownTracker((int) $this->assigningId);
        $vehicle = $this->company()->vehicles()->findOrFail((int) $this->vehicleId);

        $assignTracker->toVehicle($tracker, $vehicle, $this->company());

        $this->reset(['assigningId', 'vehicleId']);
        unset($this->trackers, $this->vehicles);

        Flux::modal('assign-vehicle')->close();
        Flux::toast(variant: 'success', text: __('Tracker assigned to the :vehicle.', ['vehicle' => $vehicle->name]));
    }

    /**
     * Take a tracker off its vehicle.
     */
    public function unassign(int $trackerId, AssignTracker $assignTracker): void
    {
        $assignTracker->toVehicle($this->ownTracker($trackerId), null, $this->company());

        unset($this->trackers, $this->vehicles);

        Flux::toast(text: __('Tracker taken off the vehicle.'));
    }

    /**
     * One of this company's trackers.
     */
    protected function ownTracker(int $trackerId): GpsDevice
    {
        $tracker = GpsDevice::findOrFail($trackerId);

        Gate::authorize('update', $tracker);

        return $tracker;
    }

    /**
     * The signed-in rental company.
     */
    protected function company(): User
    {
        /** @var User */
        return Auth::user();
    }
}; ?>

<div>
    <x-app.page-header :title="__('Your trackers')" :description="__('The GPS trackers CarHub has given you. Assign each one to the vehicle it is fitted in, and follow its position, battery and signal live.')" />

    <x-app.content class="space-y-6">
        @if ($this->trackers->isEmpty())
            <div class="rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:heading size="lg">{{ __('No trackers yet') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Once CarHub gives you a GPS tracker it appears here, ready to assign to one of your vehicles.') }}</flux:text>
            </div>
        @else
            <div wire:poll.5s class="space-y-3">
                <p class="text-sm text-zinc-500">{{ __('Refreshes every 5 seconds.') }}</p>

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($this->trackers as $tracker)
                        <div wire:key="tracker-{{ $tracker->id }}" class="flex flex-col rounded-2xl border border-zinc-200 bg-white p-5">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <a href="{{ route('company.trackers.show', $tracker) }}" wire:navigate class="font-semibold text-zinc-900 hover:text-brand-700">{{ $tracker->displayName() }}</a>
                                    @if ($tracker->imei)
                                        <div class="font-mono text-xs text-zinc-500">IMEI {{ $tracker->imei }}</div>
                                    @endif
                                </div>
                                <x-tracking.status-badges :device="$tracker" class="justify-end" />
                            </div>

                            <dl class="mt-4 grid grid-cols-3 gap-3 text-sm">
                                <div>
                                    <dt class="text-xs text-zinc-500">{{ __('Battery') }}</dt>
                                    <dd class="font-medium text-zinc-900">{{ $tracker->battery_percent !== null ? $tracker->battery_percent.'%' : '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-zinc-500">{{ __('Signal') }}</dt>
                                    <dd class="font-medium text-zinc-900">{{ $tracker->signal_dbm ? $tracker->signal_dbm.' dBm' : '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-zinc-500">{{ __('Last report') }}</dt>
                                    <dd class="font-medium text-zinc-900">{{ $tracker->last_seen_at?->diffForHumans(short: true) ?? '—' }}</dd>
                                </div>
                                <div class="col-span-3">
                                    <dt class="text-xs text-zinc-500">{{ __('Position') }}</dt>
                                    <dd class="font-mono text-zinc-900">
                                        @if ($tracker->hasPosition())
                                            {{ number_format((float) $tracker->last_latitude, 6) }}, {{ number_format((float) $tracker->last_longitude, 6) }}
                                        @else
                                            <span class="font-sans text-zinc-500">{{ __('No GPS fix yet') }}</span>
                                        @endif
                                    </dd>
                                </div>
                            </dl>

                            <div class="mt-4 border-t border-zinc-100 pt-4">
                                @if ($tracker->vehicle)
                                    <p class="text-sm text-zinc-600">{{ __('Assigned to') }} <span class="font-medium text-zinc-900">{{ $tracker->vehicle->year }} {{ $tracker->vehicle->name }}</span></p>
                                @else
                                    <p class="text-sm text-amber-700">{{ __('Not assigned to a vehicle') }}</p>
                                @endif

                                <div class="mt-3 flex flex-wrap gap-2">
                                    <flux:button size="sm" :href="route('company.trackers.show', $tracker)" wire:navigate icon="map-pin">{{ __('Live view') }}</flux:button>
                                    <flux:button size="sm" wire:click="startAssigning({{ $tracker->id }})" icon="truck">
                                        {{ $tracker->vehicle ? __('Change vehicle') : __('Assign to a vehicle') }}
                                    </flux:button>
                                    @if ($tracker->vehicle)
                                        <flux:button size="sm" variant="ghost" wire:click="unassign({{ $tracker->id }})" wire:confirm="{{ __('Take this tracker off the :vehicle?', ['vehicle' => $tracker->vehicle->name]) }}">{{ __('Unassign') }}</flux:button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </x-app.content>

    <flux:modal name="assign-vehicle" class="md:w-md">
        <form wire:submit="assignToVehicle" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Assign this tracker to a vehicle') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Choose the vehicle the tracker is fitted in. Its position is saved as trip history only while that vehicle is out on a rental.') }}</flux:text>
            </div>
            @if ($this->vehicles->isEmpty())
                <flux:callout icon="information-circle" :heading="__('All your vehicles already have a tracker.')">
                    <flux:callout.text>{{ __('Unassign a tracker from a vehicle first, or add a vehicle under My vehicles.') }}</flux:callout.text>
                </flux:callout>
            @else
                <flux:select wire:model="vehicleId" :label="__('Vehicle')" :placeholder="__('Choose a vehicle…')">
                    @foreach ($this->vehicles as $vehicle)
                        <flux:select.option :value="$vehicle->id">{{ $vehicle->year }} {{ $vehicle->name }} · {{ $vehicle->location }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="vehicle" />
            @endif
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                @if ($this->vehicles->isNotEmpty())
                    <flux:button type="submit" variant="primary">{{ __('Assign') }}</flux:button>
                @endif
            </div>
        </form>
    </flux:modal>
</div>
