<?php

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\FuelType;
use App\Enums\RegistrationStatus;
use App\Enums\Transmission;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Livewire\Forms\VehicleForm;
use App\Models\Vehicle;
use App\Actions\Tracking\AssignTracker;
use App\Actions\Tracking\ConnectGpsDevice;
use App\Models\VehicleBlackout;
use App\Models\VehiclePhoto;
use App\Models\VerificationDocument;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Vehicle listing')] class extends Component {
    use WithFileUploads;

    public ?Vehicle $vehicle = null;

    public VehicleForm $form;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $newPhotos = [];

    public string $blackoutStart = '';

    public string $blackoutEnd = '';

    public string $blackoutReason = '';

    /**
     * A freshly issued tracker token, shown once and then forgotten.
     */
    public ?string $issuedTrackerToken = null;

    /**
     * Load the listing being edited, or prepare a blank one.
     */
    public function mount(?Vehicle $vehicle = null): void
    {
        if ($vehicle?->exists) {
            Gate::authorize('update', $vehicle);

            $this->vehicle = $vehicle;
            $this->form->fillFromVehicle($vehicle);
            $this->form->registrationRequired = $this->needsNewRegistration();

            return;
        }

        Gate::authorize('create', Vehicle::class);
    }

    /**
     * The listing's saved photos, in display order.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, VehiclePhoto>
     */
    #[Computed]
    public function photos(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->vehicle?->photos()->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    /**
     * The upcoming and current date ranges the rental company has blocked.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, VehicleBlackout>
     */
    #[Computed]
    public function blackouts(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->vehicle?->blackouts()->whereDate('ends_on', '>=', today())->get()
            ?? new \Illuminate\Database\Eloquent\Collection;
    }

    /**
     * Block a date range so renters cannot book the vehicle for it.
     */
    public function addBlackout(): void
    {
        Gate::authorize('update', $this->vehicle);

        $validated = $this->validate([
            'blackoutStart' => ['required', 'date', 'after_or_equal:today'],
            'blackoutEnd' => ['required', 'date', 'after_or_equal:blackoutStart'],
            'blackoutReason' => ['nullable', 'string', 'max:100'],
        ], attributes: [
            'blackoutStart' => __('start date'),
            'blackoutEnd' => __('end date'),
        ]);

        $this->vehicle->blackouts()->create([
            'starts_on' => $validated['blackoutStart'],
            'ends_on' => $validated['blackoutEnd'],
            'reason' => filled($validated['blackoutReason']) ? $validated['blackoutReason'] : null,
        ]);

        $this->reset(['blackoutStart', 'blackoutEnd', 'blackoutReason']);
        unset($this->blackouts);
    }

    /**
     * Remove a blocked date range.
     */
    public function deleteBlackout(int $blackoutId): void
    {
        Gate::authorize('update', $this->vehicle);

        $this->vehicle->blackouts()->whereKey($blackoutId)->delete();

        unset($this->blackouts);
    }

    /**
     * Pair a GPS tracker with the vehicle, or issue a new token for it.
     */
    public function connectTracker(ConnectGpsDevice $connectGpsDevice): void
    {
        Gate::authorize('update', $this->vehicle);

        $this->issuedTrackerToken = $connectGpsDevice->handle($this->vehicle);
    }

    /**
     * Unpair the vehicle's GPS tracker. A tracker paired here is removed and its
     * token stops working immediately; an enrolled hardware tracker only comes off
     * the vehicle and stays under Your trackers.
     */
    public function disconnectTracker(AssignTracker $assignTracker): void
    {
        Gate::authorize('update', $this->vehicle);

        $device = $this->vehicle->gpsDevice;

        if ($device?->isEnrolled()) {
            $assignTracker->toVehicle($device, null, Auth::user());
        } else {
            $device?->delete();
        }

        $this->vehicle->unsetRelation('gpsDevice');
        $this->issuedTrackerToken = null;
    }

    /**
     * The feature checkboxes, including any custom features already on the listing.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function featureOptions(): array
    {
        return array_values(array_unique([...Vehicle::FEATURE_OPTIONS, ...$this->form->features]));
    }

    /**
     * Create or update the listing and store any newly uploaded photos.
     */
    public function save(): void
    {
        $this->vehicle
            ? Gate::authorize('update', $this->vehicle)
            : Gate::authorize('create', Vehicle::class);

        $this->form->plate_number = Vehicle::normalizePlate($this->form->plate_number);
        $this->form->registrationRequired = $this->needsNewRegistration();

        $validated = $this->form->validate();
        $registration = $this->form->registration;
        unset($validated['registration'], $validated['registrationRequired'], $validated['vehicleId'], $validated['limits_travel']);
        $validated = [...$validated, ...$this->form->travelArea()];

        if ($this->vehicle?->isTakenDown() && $validated['status'] === VehicleStatus::Listed->value) {
            $this->addError('form.status', __('An administrator took this listing down. It can be listed again once they allow it.'));

            return;
        }

        $this->validate([
            'newPhotos' => ['array', 'max:'.max(0, 10 - $this->photos->count())],
            'newPhotos.*' => ['image', 'max:5120'],
        ], [
            'newPhotos.max' => __('A listing can have up to 10 photos. Remove some before adding more.'),
            'newPhotos.*.image' => __('Each photo must be an image, such as a JPG or PNG.'),
            'newPhotos.*.max' => __('Each photo must be 5 MB or smaller.'),
        ]);

        $isNew = $this->vehicle === null;

        $vehicle = DB::transaction(function () use ($validated, $registration): Vehicle {
            $vehicle = $this->vehicle ?? new Vehicle;
            $vehicle->fill($validated);

            if (! $vehicle->exists) {
                $vehicle->company()->associate(Auth::user());
            }

            $vehicle->save();

            if ($registration !== null) {
                $vehicle->registrationDocuments()->create([
                    'user_id' => $vehicle->company_id,
                    'type' => DocumentType::VehicleRegistration,
                    'path' => $registration->store('documents/'.$vehicle->company_id.'/vehicles', VerificationDocument::DISK),
                    'original_name' => $registration->getClientOriginalName(),
                ]);
            }

            $position = (int) $vehicle->photos()->max('position');

            foreach ($this->newPhotos as $photo) {
                $vehicle->photos()->create([
                    'path' => $photo->store('vehicles/'.$vehicle->id, VehiclePhoto::DISK),
                    'position' => ++$position,
                ]);
            }

            return $vehicle;
        });

        $this->reset('newPhotos');
        $this->form->registration = null;

        if ($isNew) {
            session()->flash('status', __('Vehicle saved.'));

            $this->redirectRoute('company.vehicles.edit', ['vehicle' => $vehicle], navigate: true);

            return;
        }

        unset($this->photos);
        $this->vehicle = $vehicle->fresh();
        $this->form->registrationRequired = $this->needsNewRegistration();

        Flux::toast(variant: 'success', text: __('Vehicle saved.'));
    }

    /**
     * Whether this save must bring an OR/CR: there is none on file, the last one
     * was not accepted, or the plate number is being changed.
     */
    protected function needsNewRegistration(): bool
    {
        $document = $this->vehicle?->latestRegistration;

        return $document === null
            || $document->status === DocumentStatus::Rejected
            || Vehicle::normalizePlate($this->form->plate_number) !== $this->vehicle->plate_number;
    }

    /**
     * Drop a picked photo before the listing is saved.
     */
    public function discardNewPhoto(int $index): void
    {
        unset($this->newPhotos[$index]);

        $this->newPhotos = array_values($this->newPhotos);
    }

    /**
     * Move a photo one place earlier or later in the gallery.
     */
    public function movePhoto(int $photoId, string $direction): void
    {
        Gate::authorize('update', $this->vehicle);

        $photos = $this->photos->values();
        $index = $photos->search(fn (VehiclePhoto $photo): bool => $photo->id === $photoId);
        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;

        if ($index === false || ! $photos->has($swapWith)) {
            return;
        }

        $reordered = $photos->all();
        [$reordered[$index], $reordered[$swapWith]] = [$reordered[$swapWith], $reordered[$index]];

        foreach (array_values($reordered) as $position => $photo) {
            $photo->update(['position' => $position]);
        }

        unset($this->photos);
    }

    /**
     * Delete a photo from the listing.
     */
    public function deletePhoto(int $photoId): void
    {
        Gate::authorize('update', $this->vehicle);

        $photo = $this->vehicle->photos()->findOrFail($photoId);

        Storage::disk(VehiclePhoto::DISK)->delete($photo->path);
        $photo->delete();

        unset($this->photos);
    }
}; ?>

<div>
    <x-app.page-header
        :title="$vehicle ? __('Edit :name', ['name' => $vehicle->name]) : __('List a vehicle')"
        :description="__('Describe the vehicle, set its rate, and pin where renters pick it up.')"
        :back="route('company.vehicles.index')"
        :back-label="__('My vehicles')"
    >
        @if ($vehicle?->isListed())
            <x-slot:actions>
                <flux:button :href="route('vehicles.show', $vehicle)" icon="arrow-top-right-on-square" target="_blank">{{ __('View listing') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-app.page-header>

    <x-app.content width="4xl" class="space-y-8">
        @if (session('status'))
            <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
        @endif

        @if ($vehicle?->isTakenDown())
            <flux:callout variant="danger" icon="no-symbol" :heading="__('This listing was taken down by an administrator.')">
                <flux:callout.text>{{ __('Reason: :reason', ['reason' => $vehicle->moderation_reason]) }}</flux:callout.text>
                <flux:callout.text>{{ __('You can still edit it, but it stays off the marketplace until CarHub allows it back. Existing bookings are not affected.') }}</flux:callout.text>
            </flux:callout>
        @endif

        {{-- Photos upload as soon as they are picked; Save waits for them, or the listing would be saved without them. --}}
        <form
            wire:submit="save"
            class="space-y-6"
            x-data="{ photosUploading: false, photosProgress: 0, registrationUploading: false }"
            x-on:livewire-upload-start="if ($event.target.id === 'vehicle-photos') { photosUploading = true; photosProgress = 0 } if ($event.target.id === 'vehicle-registration') registrationUploading = true"
            x-on:livewire-upload-progress="if ($event.target.id === 'vehicle-photos') photosProgress = $event.detail.progress"
            x-on:livewire-upload-finish="if ($event.target.id === 'vehicle-photos') photosUploading = false; if ($event.target.id === 'vehicle-registration') registrationUploading = false"
            x-on:livewire-upload-error="if ($event.target.id === 'vehicle-photos') photosUploading = false; if ($event.target.id === 'vehicle-registration') registrationUploading = false"
            x-on:livewire-upload-cancel="if ($event.target.id === 'vehicle-photos') photosUploading = false; if ($event.target.id === 'vehicle-registration') registrationUploading = false"
        >
            <flux:card class="space-y-6">
                <flux:heading size="lg">{{ __('Vehicle details') }}</flux:heading>

                <div class="grid gap-6 sm:grid-cols-3">
                    <flux:input wire:model="form.brand" :label="__('Brand')" placeholder="Toyota" required />
                    <flux:input wire:model="form.model" :label="__('Model')" placeholder="Vios" required />
                    <flux:input wire:model="form.year" :label="__('Year')" type="number" required />
                </div>

                <div class="grid gap-6 sm:grid-cols-4">
                    <flux:select wire:model="form.type" :label="__('Body type')" :placeholder="__('Choose…')">
                        @foreach (VehicleType::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="form.transmission" :label="__('Transmission')">
                        @foreach (Transmission::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="form.fuel" :label="__('Fuel')">
                        @foreach (FuelType::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="form.seats" :label="__('Seats')" type="number" min="2" max="30" required />
                </div>

                @php($registrationStatus = $vehicle?->registrationStatus() ?? RegistrationStatus::Missing)
                <div class="space-y-4 rounded-xl border border-zinc-200 p-4" data-test="vehicle-registration">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <flux:heading size="sm">{{ __('LTO registration') }}</flux:heading>
                            <flux:text class="text-xs">{{ __('CarHub checks the plate and OR/CR of every vehicle. Renters see a "Registration verified" badge once it is checked.') }}</flux:text>
                        </div>
                        @if ($vehicle)
                            <flux:badge size="sm" :color="$registrationStatus->color()">{{ $registrationStatus->label() }}</flux:badge>
                        @endif
                    </div>

                    @if ($vehicle?->latestRegistration?->status === DocumentStatus::Rejected)
                        <flux:callout variant="danger" icon="exclamation-triangle">
                            <flux:callout.text>{{ __('The last OR/CR was not accepted: :reason Upload a new one.', ['reason' => $vehicle->latestRegistration->rejection_reason]) }}</flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="grid gap-6 sm:grid-cols-2">
                        <flux:input wire:model="form.plate_number" :label="__('Plate number')" placeholder="ABC 1234" class="uppercase" required />
                        <flux:input wire:model="form.registration_expires_on" :label="__('Registration valid until')" type="date" required />
                    </div>

                    <flux:field>
                        <flux:label>{{ $form->registrationRequired ? __('OR/CR photo or scan') : __('Replace the OR/CR (optional)') }}</flux:label>
                        <input id="vehicle-registration" type="file" wire:model="form.registration" accept="image/*,application/pdf" class="peer sr-only" />
                        @if ($form->registration)
                            <div x-show="! registrationUploading" class="flex min-w-0 items-center gap-2 rounded-lg border border-green-600/30 bg-green-50 p-3 text-sm text-green-800">
                                <flux:icon.check-circle variant="mini" class="shrink-0" />
                                <span class="truncate">{{ $form->registration->getClientOriginalName() }}</span>
                            </div>
                        @else
                            <x-upload.picker
                                for="vehicle-registration"
                                icon="document-text"
                                :title="__('Photo or scan of the Official Receipt and Certificate of Registration')"
                                :hint="__('JPG, PNG, or PDF up to 5 MB. The plate number and owner must be readable.')"
                                x-show="! registrationUploading"
                            />
                        @endif
                        <div x-show="registrationUploading" x-cloak class="flex items-center gap-2 text-sm text-zinc-600"><flux:icon.loading class="size-4" /> {{ __('Uploading…') }}</div>
                        <flux:error name="form.registration" />
                    </flux:field>

                    @if ($vehicle?->latestRegistration && ! $form->registrationRequired)
                        <flux:link :href="route('documents.show', $vehicle->latestRegistration)" target="_blank" class="text-sm">{{ __('View the OR/CR on file') }}</flux:link>
                    @endif
                </div>

                <flux:textarea wire:model="form.description" :label="__('Description')" rows="4" :placeholder="__('Condition, what the vehicle is good for, anything renters should know.')" />

                <flux:checkbox.group wire:model="form.features" :label="__('Features')" class="grid gap-3 [overflow-wrap:anywhere] sm:grid-cols-3">
                    @foreach ($this->featureOptions as $feature)
                        <flux:checkbox wire:key="feature-{{ $loop->index }}" :value="$feature" :label="$feature" />
                    @endforeach
                </flux:checkbox.group>
            </flux:card>

            <flux:card class="space-y-6">
                <flux:heading size="lg">{{ __('Pricing & availability') }}</flux:heading>

                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:input wire:model="form.price_per_day" :label="__('Daily rate (₱)')" type="number" min="20" step="1" required />

                    <flux:select wire:model="form.status" :label="__('Listing status')">
                        @foreach (VehicleStatus::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:switch wire:model="form.instant_book" :label="__('Instant book')" :description="__('Approve matching requests automatically instead of reviewing each one.')" />

                <div class="space-y-4" data-test="travel-area">
                    <flux:switch wire:model.live="form.limits_travel" :label="__('Limit how far renters may go')" :description="__('Renters pin their destination when booking. One beyond the free area adds your per-km rate, there and back, to the price. If the GPS tracker places the car farther still, the renter owes you the difference at return.')" />

                    @if ($form->limits_travel)
                        <div class="grid gap-6 sm:grid-cols-2">
                            <flux:input wire:model="form.travel_radius_km" :label="__('Free travel area (km from pickup)')" type="number" min="5" max="1000" step="1" placeholder="50" />
                            <flux:input wire:model="form.out_of_area_rate_per_km" :label="__('Rate per extra km (₱)')" type="number" min="1" max="500" step="1" placeholder="15" />
                        </div>
                    @endif
                </div>
            </flux:card>

            <flux:card class="space-y-6">
                <flux:heading size="lg">{{ __('Pickup location') }}</flux:heading>

                <flux:input wire:model="form.location" :label="__('Area or city')" placeholder="Cebu City" required />

                <div
                    x-data="locationPicker({ latitude: @js($form->latitude), longitude: @js($form->longitude), latProperty: 'form.latitude', lngProperty: 'form.longitude' })"
                    class="space-y-3"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:text>{{ __('Click the map or drag the pin to set the exact pickup point.') }}</flux:text>
                        <flux:button size="sm" icon="map-pin" x-on:click="useMyLocation()">{{ __('Use my location') }}</flux:button>
                    </div>

                    <div wire:ignore>
                        <div x-ref="map" class="z-0 h-80 w-full rounded-lg border border-zinc-200 dark:border-zinc-700"></div>
                    </div>

                    <flux:text class="text-xs">
                        @if ($form->latitude !== null && $form->longitude !== null)
                            {{ __('Pinned at :lat, :lng', ['lat' => number_format($form->latitude, 5), 'lng' => number_format($form->longitude, 5)]) }}
                        @else
                            {{ __('No pin yet.') }}
                        @endif
                    </flux:text>
                    <flux:error name="form.latitude" />
                </div>
            </flux:card>

            <flux:card class="space-y-6">
                <flux:heading size="lg">{{ __('Photos') }}</flux:heading>

                @if ($this->photos->isNotEmpty())
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                        @foreach ($this->photos as $photo)
                            <div wire:key="photo-{{ $photo->id }}" class="space-y-2">
                                <img src="{{ $photo->url() }}" alt="" class="aspect-[4/3] w-full rounded-lg object-cover" />
                                <div class="flex justify-between gap-1">
                                    <flux:button size="xs" icon="arrow-left" wire:click="movePhoto({{ $photo->id }}, 'up')" :disabled="$loop->first" :aria-label="__('Move earlier')" />
                                    <flux:button size="xs" icon="trash" variant="danger" wire:click="deletePhoto({{ $photo->id }})" wire:confirm="{{ __('Delete this photo?') }}" :aria-label="__('Delete photo')" />
                                    <flux:button size="xs" icon="arrow-right" wire:click="movePhoto({{ $photo->id }}, 'down')" :disabled="$loop->last" :aria-label="__('Move later')" />
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                <flux:field>
                    <flux:label>{{ __('Add photos') }}</flux:label>

                    <input id="vehicle-photos" type="file" wire:model="newPhotos" accept="image/*" multiple class="peer sr-only" />

                    <div x-show="photosUploading" x-cloak role="status" class="min-w-0 rounded-xl border border-zinc-200 p-4 dark:border-white/10">
                        <div class="flex items-center gap-3 text-sm font-medium text-zinc-800 dark:text-white">
                            <flux:icon.loading class="size-5 shrink-0 text-brand-600" />
                            <span>{{ __('Uploading photos…') }} <span x-text="photosProgress + '%'"></span></span>
                        </div>
                        <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10">
                            <div class="h-full rounded-full bg-brand-600 transition-[width] duration-300 ease-out" x-bind:style="{ width: photosProgress + '%' }"></div>
                        </div>
                    </div>

                    <x-upload.picker
                        for="vehicle-photos"
                        icon="photo"
                        :title="$newPhotos ? __('Add more photos') : __('Take photos or choose from your gallery')"
                        :hint="__('Up to 10 photos, 5 MB each. The first photo is the cover.')"
                        x-show="! photosUploading"
                        data-test="vehicle-photos-picker"
                    />

                    <flux:error name="newPhotos" />
                    <flux:error name="newPhotos.*" />
                </flux:field>

                @if ($newPhotos)
                    <div x-show="! photosUploading" class="space-y-3" data-test="new-photos">
                        <flux:text>{{ trans_choice(':count new photo will be added when you save.|:count new photos will be added when you save.', count($newPhotos)) }}</flux:text>
                        <div class="grid grid-cols-3 gap-3 sm:grid-cols-5">
                            @foreach ($newPhotos as $index => $newPhoto)
                                <div wire:key="new-photo-{{ $index }}-{{ $newPhoto->getFilename() }}" class="relative">
                                    @if ($newPhoto->isPreviewable())
                                        <img src="{{ $newPhoto->temporaryUrl() }}" alt="" class="aspect-4/3 w-full rounded-lg object-cover" />
                                    @else
                                        <span class="flex aspect-4/3 w-full items-center justify-center rounded-lg bg-zinc-100 text-zinc-400 dark:bg-white/10">
                                            <flux:icon.photo />
                                        </span>
                                    @endif
                                    <div class="absolute end-1 top-1">
                                        <flux:button size="xs" icon="x-mark" wire:click="discardNewPhoto({{ $index }})" :aria-label="__('Remove photo')" />
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </flux:card>

            {{-- Phones: hint, Save, Cancel stacked. Wider screens: hint on the left, Cancel then Save on the right. --}}
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end">
                <flux:text x-show="photosUploading" x-cloak class="text-center text-sm sm:me-auto sm:text-start">{{ __('Save is ready once the photos finish uploading.') }}</flux:text>
                {{-- A disabled submit button also stops Enter in a field from saving mid-upload. --}}
                <flux:button type="submit" variant="primary" class="sm:order-last" data-test="save-vehicle" x-bind:disabled="photosUploading || registrationUploading">{{ __('Save vehicle') }}</flux:button>
                <flux:button :href="route('company.vehicles.index')" variant="ghost" wire:navigate>{{ __('Cancel') }}</flux:button>
            </div>
        </form>

            @if ($vehicle)
                <flux:card class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Unavailable dates') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Block days you need the vehicle yourself or it is in the shop. Renters cannot book across them.') }}</flux:text>
                    </div>

                    @if ($this->blackouts->isNotEmpty())
                        <ul class="divide-y divide-zinc-100 dark:divide-zinc-700">
                            @foreach ($this->blackouts as $blackout)
                                <li wire:key="blackout-{{ $blackout->id }}" class="flex items-center justify-between gap-4 py-2 text-sm">
                                    <span class="min-w-0 [overflow-wrap:anywhere]">
                                        <span class="font-medium">{{ $blackout->starts_on->format('M j, Y') }} &ndash; {{ $blackout->ends_on->format('M j, Y') }}</span>
                                        @if ($blackout->reason)
                                            <span class="text-zinc-500">&middot; {{ $blackout->reason }}</span>
                                        @endif
                                    </span>
                                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="deleteBlackout({{ $blackout->id }})" :aria-label="__('Remove blocked dates')" />
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <div class="grid items-end gap-4 sm:grid-cols-[1fr_1fr_2fr_auto]">
                        <flux:input type="date" wire:model="blackoutStart" :label="__('From')" min="{{ now()->toDateString() }}" />
                        <flux:input type="date" wire:model="blackoutEnd" :label="__('Until')" min="{{ now()->toDateString() }}" />
                        <flux:input wire:model="blackoutReason" :label="__('Reason (optional)')" :placeholder="__('e.g. Maintenance')" />
                        <flux:button wire:click="addBlackout">{{ __('Block dates') }}</flux:button>
                    </div>
                </flux:card>
            @endif

            @if ($vehicle)
                <flux:card class="space-y-5">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <flux:heading size="lg">{{ __('GPS tracker') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('The tracker fitted to this vehicle. Its trip history is recorded only while the vehicle is out on a rental.') }}</flux:text>
                        </div>
                        @if ($vehicle->gpsDevice)
                            <flux:badge :color="$vehicle->gpsDevice->isOnline() ? 'green' : 'zinc'">
                                {{ $vehicle->gpsDevice->isOnline() ? __('Online') : ($vehicle->gpsDevice->last_seen_at ? __('Last seen :time', ['time' => $vehicle->gpsDevice->last_seen_at->diffForHumans()]) : __('Never connected')) }}
                            </flux:badge>
                        @endif
                    </div>

                    @if ($issuedTrackerToken)
                        <flux:callout variant="warning" icon="key" :heading="__('Copy this token into the tracker now — it will not be shown again.')">
                            <flux:callout.text>
                                <code class="block break-all rounded bg-white px-2 py-1 font-mono text-xs text-zinc-900" data-test="tracker-token">{{ $issuedTrackerToken }}</code>
                            </flux:callout.text>
                        </flux:callout>

                        <div class="space-y-2 text-sm">
                            <p class="font-medium text-zinc-900">{{ __('Have the tracker send its position like this:') }}</p>
                            <pre class="overflow-x-auto rounded-xl bg-zinc-900 p-4 text-xs text-zinc-100">POST {{ route('api.tracking.pings') }}
Authorization: Bearer {{ $issuedTrackerToken }}
Content-Type: application/json

{"lat": 10.3157, "lng": 123.8854, "speed": 42.5, "heading": 90}</pre>
                            <p class="text-xs text-zinc-500">{{ __('Send one fix every 15–30 seconds. Speed is in km/h and heading in degrees; both are optional. After losing signal, send buffered fixes together as {"pings": [...]} with a recorded_at time on each.') }}</p>
                        </div>
                    @endif

                    @if ($vehicle->gpsDevice?->isEnrolled())
                        <p class="text-sm text-zinc-600">
                            {{ __(':tracker is assigned to this vehicle.', ['tracker' => $vehicle->gpsDevice->displayName()]) }}
                            <span class="font-mono text-xs text-zinc-500">IMEI {{ $vehicle->gpsDevice->imei }}</span>
                        </p>
                    @elseif (! $vehicle->gpsDevice && Auth::user()->trackers()->whereNull('vehicle_id')->exists())
                        <p class="text-sm text-zinc-600">{{ __('You have trackers that are not assigned to a vehicle yet. Assign one from Your trackers.') }}</p>
                    @endif

                    <div class="flex flex-wrap gap-2">
                        @if ($vehicle->gpsDevice?->isEnrolled())
                            <flux:button :href="route('company.trackers.show', $vehicle->gpsDevice)" wire:navigate icon="map-pin">{{ __('Live view') }}</flux:button>
                            <flux:button wire:click="disconnectTracker" wire:confirm="{{ __('Take this tracker off the vehicle? It stays under Your trackers.') }}" variant="danger">{{ __('Unassign') }}</flux:button>
                        @elseif ($vehicle->gpsDevice)
                            <flux:button wire:click="connectTracker" wire:confirm="{{ __('Issue a new token? The tracker will stop reporting until you update it.') }}" icon="arrow-path">{{ __('New token') }}</flux:button>
                            <flux:button wire:click="disconnectTracker" wire:confirm="{{ __('Disconnect this tracker?') }}" variant="danger">{{ __('Disconnect') }}</flux:button>
                        @else
                            <flux:button :href="route('company.trackers.index')" wire:navigate icon="map-pin">{{ __('Your trackers') }}</flux:button>
                            <flux:button wire:click="connectTracker" icon="signal" data-test="connect-tracker">{{ __('Pair a tracker by token') }}</flux:button>
                        @endif
                    </div>
                </flux:card>
            @endif
    </x-app.content>
</div>
