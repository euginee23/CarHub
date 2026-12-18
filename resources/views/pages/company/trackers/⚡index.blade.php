<?php

use App\Actions\Tracking\AssignTracker;
use App\Actions\Tracking\RequestTrackers;
use App\Livewire\Forms\TrackerRequestForm;
use App\Models\GpsDevice;
use App\Models\TrackerRequest;
use App\Models\User;
use App\Models\Vehicle;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Illuminate\Support\Str;
use Livewire\Component;

new #[Title('Your trackers')] class extends Component {
    public ?int $assigningId = null;

    public string $vehicleId = '';

    public string $vehicleSearch = '';

    public TrackerRequestForm $requestForm;

    /**
     * The company's latest tracker requests, newest first.
     *
     * @return Collection<int, TrackerRequest>
     */
    #[Computed]
    public function trackerRequests(): Collection
    {
        return $this->company()->trackerRequests()->latest()->latest('id')->take(5)->get();
    }

    /**
     * The request still waiting for CarHub, if any.
     */
    #[Computed]
    public function pendingRequest(): ?TrackerRequest
    {
        return $this->trackerRequests->first(fn (TrackerRequest $request) => $request->isPending());
    }

    /**
     * The company's vehicles without a tracker, which a request can name.
     *
     * @return Collection<int, Vehicle>
     */
    #[Computed]
    public function vehiclesWithoutTracker(): Collection
    {
        return $this->company()->vehicles()->whereDoesntHave('gpsDevice')->orderBy('brand')->orderBy('model')->get();
    }

    /**
     * Open the dialog for asking CarHub for trackers.
     */
    public function startRequest(): void
    {
        $this->requestForm->reset();
        $this->requestForm->fillFromCompany($this->company());
        $this->resetValidation();

        Flux::modal('request-trackers')->show();
    }

    /**
     * Keep the number of trackers at least the number of vehicles chosen.
     */
    public function updatedRequestFormVehicleIds(): void
    {
        $this->requestForm->matchQuantityToVehicles();
    }

    /**
     * Send the request to CarHub's administrators.
     */
    public function sendRequest(RequestTrackers $requestTrackers): void
    {
        $this->requestForm->validate();

        $request = $requestTrackers->handle(
            $this->company(),
            $this->requestForm->company_name,
            $this->requestForm->company_address,
            $this->requestForm->quantity,
            $this->requestForm->vehicle_ids,
            $this->requestForm->note,
        );

        $this->requestForm->reset();
        unset($this->trackerRequests, $this->pendingRequest);

        Flux::modal('request-trackers')->close();
        Flux::toast(variant: 'success', text: trans_choice('Request sent. CarHub will tell you once it answers your request for :count tracker.|Request sent. CarHub will tell you once it answers your request for :count trackers.', $request->quantity, ['count' => $request->quantity]));
    }

    /**
     * Take back a request CarHub has not answered yet.
     */
    public function cancelRequest(int $requestId, RequestTrackers $requestTrackers): void
    {
        $requestTrackers->cancel($this->company()->trackerRequests()->findOrFail($requestId), $this->company());

        unset($this->trackerRequests, $this->pendingRequest);

        Flux::toast(text: __('Request cancelled.'));
    }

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
     * The assignable vehicles that match the dialog's search, each word against the
     * brand, model, plate number, location, type or year. A vehicle that carries a
     * tracker here (its gpsDevice) is the one the tracker is fitted to now.
     *
     * @return Collection<int, Vehicle>
     */
    #[Computed]
    public function vehicles(): Collection
    {
        return $this->assignableVehicles()
            ->with(['coverPhoto', 'gpsDevice:id,vehicle_id'])
            ->when(filled($this->vehicleSearch), function (Builder $query): void {
                foreach (Str::of($this->vehicleSearch)->squish()->explode(' ')->filter() as $word) {
                    $query->where(fn (Builder $query) => $query
                        ->where('brand', 'like', '%'.$word.'%')
                        ->orWhere('model', 'like', '%'.$word.'%')
                        ->orWhere('plate_number', 'like', '%'.$word.'%')
                        ->orWhere('location', 'like', '%'.$word.'%')
                        ->orWhere('type', 'like', '%'.$word.'%')
                        ->orWhere('year', 'like', '%'.$word.'%'));
                }
            })
            ->orderBy('brand')
            ->orderBy('model')
            ->orderByDesc('year')
            ->get();
    }

    /**
     * How many vehicles can take the tracker being assigned, before any search.
     */
    #[Computed]
    public function assignableCount(): int
    {
        return $this->assignableVehicles()->count();
    }

    /**
     * How many of the company's vehicles carry another tracker, and so are not offered.
     */
    #[Computed]
    public function vehiclesWithOtherTracker(): int
    {
        return $this->company()->vehicles()->count() - $this->assignableCount;
    }

    /**
     * The vehicle chosen in the dialog, shown even when the search hides it.
     */
    #[Computed]
    public function chosenVehicle(): ?Vehicle
    {
        return $this->vehicleId === '' ? null : $this->company()->vehicles()->find((int) $this->vehicleId);
    }

    /**
     * The company's vehicles that can take a tracker: those without one, plus the
     * vehicle the tracker being assigned is already fitted to.
     *
     * @return HasMany<Vehicle, User>
     */
    protected function assignableVehicles(): HasMany
    {
        return $this->company()->vehicles()
            ->where(fn (Builder $query) => $query->whereDoesntHave('gpsDevice')
                ->when($this->assigningId, fn (Builder $query, int $trackerId) => $query->orWhereHas('gpsDevice', fn (Builder $query) => $query->whereKey($trackerId))));
    }

    /**
     * Open the dialog for fitting a tracker to a vehicle.
     */
    public function startAssigning(int $trackerId): void
    {
        $tracker = $this->ownTracker($trackerId);

        $this->assigningId = $tracker->id;
        $this->vehicleId = (string) ($tracker->vehicle_id ?? '');
        $this->vehicleSearch = '';
        $this->resetValidation();
        unset($this->vehicles, $this->assignableCount, $this->vehiclesWithOtherTracker, $this->chosenVehicle);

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

        $this->reset(['assigningId', 'vehicleId', 'vehicleSearch']);
        unset($this->trackers, $this->vehicles, $this->assignableCount, $this->vehiclesWithOtherTracker, $this->chosenVehicle);

        Flux::modal('assign-vehicle')->close();
        Flux::toast(variant: 'success', text: __('Tracker assigned to the :vehicle.', ['vehicle' => $vehicle->name]));
    }

    /**
     * Take a tracker off its vehicle.
     */
    public function unassign(int $trackerId, AssignTracker $assignTracker): void
    {
        $assignTracker->toVehicle($this->ownTracker($trackerId), null, $this->company());

        unset($this->trackers, $this->vehicles, $this->assignableCount, $this->vehiclesWithOtherTracker);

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
    <x-app.page-header :title="__('Your trackers')" :description="__('The GPS trackers CarHub has given you. Assign each one to the vehicle it is fitted in, and follow its position, battery and signal live.')">
        @unless ($this->pendingRequest)
            <x-slot:actions>
                <flux:button variant="primary" icon="signal" wire:click="startRequest" data-test="request-trackers">{{ __('Request a GPS tracker') }}</flux:button>
            </x-slot:actions>
        @endunless
    </x-app.page-header>

    <x-app.content class="space-y-6">
        <flux:error name="request" />

        @if ($this->trackerRequests->isNotEmpty())
            <section class="space-y-3" data-test="tracker-requests">
                <flux:heading size="lg">{{ __('Your requests to CarHub') }}</flux:heading>
                <div class="divide-y divide-zinc-100 overflow-hidden rounded-2xl border border-zinc-200 bg-white">
                    @foreach ($this->trackerRequests as $trackerRequest)
                        <div wire:key="tracker-request-{{ $trackerRequest->id }}" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start sm:justify-between" data-test="tracker-request">
                            <div class="min-w-0 space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-zinc-900">{{ trans_choice(':count GPS tracker|:count GPS trackers', $trackerRequest->quantity, ['count' => $trackerRequest->quantity]) }}</span>
                                    <flux:badge size="sm" :color="$trackerRequest->status->color()">{{ $trackerRequest->status->label() }}</flux:badge>
                                </div>
                                <p class="text-xs text-zinc-500">{{ __('Asked :date', ['date' => $trackerRequest->created_at?->format('M j, Y g:i A')]) }}</p>
                                @if ($trackerRequest->company_address)
                                    <p class="text-sm text-zinc-600">{{ $trackerRequest->company_name }} &middot; {{ $trackerRequest->company_address }}</p>
                                @endif
                                @php($named = $trackerRequest->vehicles())
                                @if ($named->isNotEmpty())
                                    <p class="text-sm text-zinc-600">{{ __('For: :vehicles', ['vehicles' => $named->map(fn ($vehicle) => $vehicle->name)->implode(', ')]) }}</p>
                                @endif
                                @if ($trackerRequest->note)
                                    <p class="text-sm text-zinc-600">{{ __('Your note: :note', ['note' => $trackerRequest->note]) }}</p>
                                @endif
                                @if ($trackerRequest->answer_note)
                                    <p class="rounded-lg bg-zinc-50 px-3 py-2 text-sm text-zinc-700">{{ __('CarHub: :note', ['note' => $trackerRequest->answer_note]) }}</p>
                                @endif
                            </div>
                            @if ($trackerRequest->isPending())
                                <flux:button size="sm" variant="ghost" wire:click="cancelRequest({{ $trackerRequest->id }})" wire:confirm="{{ __('Cancel this request?') }}" class="shrink-0">{{ __('Cancel request') }}</flux:button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($this->trackers->isEmpty())
            <div class="rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:heading size="lg">{{ __('No trackers yet') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Once CarHub gives you a GPS tracker it appears here, ready to assign to one of your vehicles.') }}</flux:text>
                @unless ($this->pendingRequest)
                    <flux:button class="mt-5" variant="primary" icon="signal" wire:click="startRequest">{{ __('Request a GPS tracker') }}</flux:button>
                @endunless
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

    <flux:modal name="request-trackers" class="md:w-lg">
        <form wire:submit="sendRequest" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Request GPS trackers from CarHub') }}</flux:heading>
                <flux:text class="mt-2">{{ __('CarHub\'s administrators review your request and tell you when they approve it. The trackers then appear on this page, ready to fit to your vehicles.') }}</flux:text>
            </div>

            <flux:input wire:model="requestForm.company_name" :label="__('Company name')" :placeholder="__('e.g. EZ Car Rental')" autocomplete="organization" data-test="tracker-company-name" />
            <flux:textarea
                wire:model="requestForm.company_address"
                :label="__('Complete company address')"
                :description="__('Where CarHub delivers and fits the trackers: house or unit no., street, barangay, city or municipality, province, ZIP code.')"
                :placeholder="__('e.g. 123 Rizal St., Brgy. Poblacion, Pagadian City, Zamboanga del Sur 7016')"
                rows="2"
                autocomplete="street-address"
                data-test="tracker-company-address"
            />
            <flux:error name="company_address" />

            @if ($this->vehiclesWithoutTracker->isNotEmpty())
                <flux:checkbox.group wire:model.live="requestForm.vehicle_ids" :label="__('Which vehicles need one? (optional)')">
                    @foreach ($this->vehiclesWithoutTracker as $vehicle)
                        <flux:checkbox :value="(string) $vehicle->id" :label="$vehicle->year.' '.$vehicle->name" :description="$vehicle->location" />
                    @endforeach
                </flux:checkbox.group>
            @endif

            <flux:input type="number" min="1" max="{{ TrackerRequest::MAX_QUANTITY }}" wire:model="requestForm.quantity" :label="__('How many trackers?')" data-test="tracker-quantity" />
            <flux:textarea wire:model="requestForm.note" :label="__('Note for CarHub (optional)')" rows="3" :placeholder="__('e.g. where to deliver them, or when your cars are available for fitting')" />
            <flux:error name="quantity" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="send-tracker-request">{{ __('Send request') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="assign-vehicle" class="w-full md:w-md">
        <form wire:submit="assignToVehicle" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Assign this tracker to a vehicle') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Choose the vehicle the tracker is fitted in. Its position is saved as trip history only while that vehicle is out on a rental.') }}</flux:text>
            </div>
            @if ($this->assignableCount === 0)
                <flux:callout icon="information-circle" :heading="__('All your vehicles already have a tracker.')">
                    <flux:callout.text>{{ __('Unassign a tracker from a vehicle first, or add a vehicle under My vehicles.') }}</flux:callout.text>
                </flux:callout>
            @else
                <div class="space-y-3">
                    <div class="flex items-baseline justify-between gap-3">
                        <flux:label>{{ __('Vehicle') }}</flux:label>
                        @if ($this->chosenVehicle)
                            <span class="min-w-0 truncate text-sm text-zinc-500" data-test="chosen-vehicle">{{ __('Chosen: :vehicle', ['vehicle' => trim($this->chosenVehicle->year.' '.$this->chosenVehicle->name.($this->chosenVehicle->plate_number ? ' · '.$this->chosenVehicle->plate_number : ''))]) }}</span>
                        @endif
                    </div>

                    <flux:input
                        wire:model.live.debounce.250ms="vehicleSearch"
                        icon="magnifying-glass"
                        :placeholder="__('Search a car, plate, or city')"
                        clearable
                        autocomplete="off"
                        data-test="vehicle-search"
                    />

                    <div class="max-h-72 divide-y divide-zinc-100 overflow-y-auto rounded-xl border border-zinc-200" role="radiogroup" aria-label="{{ __('Vehicle') }}">
                        @forelse ($this->vehicles as $vehicle)
                            <label
                                wire:key="vehicle-option-{{ $vehicle->id }}"
                                @class([
                                    'flex cursor-pointer items-center gap-3 px-3.5 py-2.5 transition hover:bg-zinc-50',
                                    'bg-brand-50/60' => $vehicleId === (string) $vehicle->id,
                                ])
                                data-test="vehicle-option"
                            >
                                <input type="radio" wire:model.live="vehicleId" value="{{ $vehicle->id }}" class="size-4 shrink-0 accent-brand-600" />
                                <x-marketing.vehicle-image :vehicle="$vehicle" :caption="false" class="aspect-[4/3] !w-12 shrink-0 rounded-md sm:!w-14" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold text-zinc-900 [overflow-wrap:anywhere]">{{ $vehicle->year }} {{ $vehicle->name }}</span>
                                    <span class="block text-xs text-zinc-500 [overflow-wrap:anywhere]">
                                        @if ($vehicle->plate_number)<span class="whitespace-nowrap font-mono">{{ $vehicle->plate_number }}</span> &middot; @endif{{ $vehicle->location }}
                                    </span>
                                </span>
                                @if ($vehicle->gpsDevice)
                                    <flux:badge size="sm" color="blue" class="shrink-0">{{ __('Fitted now') }}</flux:badge>
                                @else
                                    <flux:badge size="sm" :color="$vehicle->status->color()" class="shrink-0">{{ $vehicle->status->label() }}</flux:badge>
                                @endif
                            </label>
                        @empty
                            <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('None of your vehicles matches “:search”.', ['search' => $vehicleSearch]) }}</p>
                        @endforelse
                    </div>

                    @if ($this->vehiclesWithOtherTracker > 0)
                        <flux:text class="text-xs">{{ trans_choice('{1} :count vehicle already has another tracker, so it is not listed.|[2,*] :count vehicles already have another tracker, so they are not listed.', $this->vehiclesWithOtherTracker, ['count' => $this->vehiclesWithOtherTracker]) }}</flux:text>
                    @endif

                    <flux:error name="vehicleId" />
                    <flux:error name="vehicle" />
                </div>
            @endif
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                @if ($this->assignableCount > 0)
                    <flux:button type="submit" variant="primary">{{ __('Assign') }}</flux:button>
                @endif
            </div>
        </form>
    </flux:modal>
</div>
