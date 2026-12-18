<?php

use App\Actions\Bookings\RaiseSafetyAlert;
use App\Enums\SafetyAlertKind;
use App\Models\Booking;
use App\Models\SafetyAlert;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Booking $booking;

    public string $kind = '';

    public string $message = '';

    /**
     * Where the renter's phone says they are, when they allow it.
     */
    public ?float $latitude = null;

    public ?float $longitude = null;

    /**
     * The renter's help requests on this trip, newest first.
     *
     * @return Collection<int, SafetyAlert>
     */
    #[Computed]
    public function alerts(): Collection
    {
        return $this->booking->safetyAlerts()->with('resolver')->get();
    }

    /**
     * Tell the rental company and CarHub the renter needs help, and where they are.
     */
    public function sendAlert(RaiseSafetyAlert $raiseSafetyAlert): void
    {
        Gate::authorize('raiseSafetyAlert', $this->booking);

        $this->validate([
            'kind' => ['required', Rule::enum(SafetyAlertKind::class)],
            'message' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ], ['kind.required' => __('Choose what kind of help you need.')]);

        $raiseSafetyAlert->handle(
            $this->booking,
            Auth::user(),
            SafetyAlertKind::from($this->kind),
            filled($this->message) ? trim($this->message) : null,
            $this->latitude,
            $this->longitude,
        );

        $this->reset(['kind', 'message']);
        unset($this->alerts);

        Flux::modal('safety-alert')->close();
        Flux::toast(variant: 'success', text: __('Help request sent. The rental company and CarHub have been alerted.'));
    }
}; ?>

@php
    $renter = $booking->renter;
    $smsIntro = __('I need help. I am renting a :vehicle (:plate) from :company, booking :reference.', [
        'vehicle' => $booking->vehicle->name,
        'plate' => $booking->vehicle->plate_number ?? __('no plate on file'),
        'company' => $booking->company->displayName(),
        'reference' => $booking->reference,
    ]);
@endphp

<div
    x-data="{
        locating: false,
        located: false,
        locationFailed: false,
        coords: null,
        locate() {
            if (this.located || this.locating) { return; }
            if (! navigator.geolocation) { this.locationFailed = true; return; }
            this.locating = true;
            navigator.geolocation.getCurrentPosition(({ coords }) => {
                this.coords = { lat: Number(coords.latitude.toFixed(7)), lng: Number(coords.longitude.toFixed(7)) };
                $wire.latitude = this.coords.lat;
                $wire.longitude = this.coords.lng;
                this.locating = false;
                this.located = true;
            }, () => { this.locating = false; this.locationFailed = true; }, { enableHighAccuracy: true, timeout: 10000 });
        },
        smsLink(phone) {
            const where = this.coords ? ' {{ __('I am here:') }} https://www.google.com/maps/search/?api=1&query=' + this.coords.lat + ',' + this.coords.lng : '';

            return 'sms:' + phone + '?&body=' + encodeURIComponent(@js($smsIntro) + where);
        },
    }"
    data-test="safety-card"
>
    <flux:card class="space-y-4 border-red-200">
        <div>
            <flux:heading class="flex items-center gap-2">
                <flux:icon.shield-check variant="mini" class="size-5 text-red-600" />
                {{ __('Your safety') }}
            </flux:heading>
            <flux:text class="mt-1">{{ __('In an emergency, call 911 first. Then press Get help so the rental company and CarHub know where you are.') }}</flux:text>
        </div>

        @can('raiseSafetyAlert', $booking)
            <flux:modal.trigger name="safety-alert">
                <flux:button variant="danger" icon="lifebuoy" class="w-full" x-on:click="locate()" data-test="open-safety-alert">{{ __('Get help') }}</flux:button>
            </flux:modal.trigger>
        @endcan

        <div class="grid gap-2">
            <flux:button href="tel:911" icon="phone" size="sm" data-test="call-911">{{ __('Call 911 (emergency hotline)') }}</flux:button>

            @if (filled($booking->company->phone))
                <flux:button :href="'tel:'.$booking->company->phone" icon="phone" size="sm">{{ __('Call the rental company') }}</flux:button>
            @endif

            @if (filled($renter->emergency_contact_phone))
                <flux:button :href="'tel:'.$renter->emergency_contact_phone" icon="phone" size="sm" class="[&>span]:truncate" data-test="call-emergency-contact">
                    {{ __('Call :name', ['name' => $renter->emergency_contact_name]) }}
                </flux:button>
                <flux:button
                    icon="chat-bubble-left-ellipsis"
                    size="sm"
                    class="[&>span]:truncate"
                    x-on:click="locate()"
                    x-bind:href="smsLink(@js($renter->emergency_contact_phone))"
                    :href="'sms:'.$renter->emergency_contact_phone"
                    data-test="text-emergency-contact"
                >
                    {{ __('Text :name where I am', ['name' => $renter->emergency_contact_name]) }}
                </flux:button>
            @endif
        </div>

        @foreach ($this->alerts as $alert)
            <div wire:key="alert-{{ $alert->id }}" @class([
                'rounded-lg px-3 py-2.5 text-sm',
                'bg-red-50 text-red-800' => $alert->isOpen(),
                'bg-emerald-50 text-emerald-800' => ! $alert->isOpen(),
            ]) data-test="safety-alert-status">
                <p class="font-semibold">
                    {{ $alert->isOpen()
                        ? __(':kind alert sent :time', ['kind' => $alert->kind->label(), 'time' => $alert->created_at->format('M j, g:i A')])
                        : __(':kind alert handled', ['kind' => $alert->kind->label()]) }}
                </p>
                <p class="mt-0.5">
                    {{ $alert->isOpen()
                        ? __('The rental company and CarHub were alerted. Keep your phone near you.')
                        : ($alert->resolution_note ?? __('Marked as handled :time.', ['time' => $alert->resolved_at?->format('M j, g:i A')])) }}
                </p>
            </div>
        @endforeach

        <details class="group text-sm text-zinc-600">
            <summary class="cursor-pointer font-medium text-zinc-800">{{ __('How CarHub keeps renters safe') }}</summary>
            <ul class="mt-2 list-inside list-disc space-y-1">
                <li>{{ __('Every rental company is checked: business permit and a representative\'s ID.') }}</li>
                <li>{{ __('Every listed car\'s OR/CR is checked. Match the plate on your booking with the car you get.') }}</li>
                <li>{{ __('CarHub holds your payment until you confirm you have the car.') }}</li>
                <li>{{ __('A signed contract and condition photos protect you if there is a dispute.') }}</li>
                <li>{{ __('Cars with a GPS tracker can be found quickly if something goes wrong.') }}</li>
            </ul>
        </details>
    </flux:card>

    @can('raiseSafetyAlert', $booking)
        <flux:modal name="safety-alert" class="md:w-lg">
            <form wire:submit="sendAlert" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Get help') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('CarHub and the rental company are alerted at once, with your location and your phone number.') }}</flux:text>
                </div>

                <flux:callout variant="danger" icon="phone">
                    <flux:callout.text>
                        {{ __('If anyone is hurt or in danger, call 911 now.') }}
                        <a href="tel:911" class="font-semibold underline">{{ __('Call 911') }}</a>
                    </flux:callout.text>
                </flux:callout>

                <flux:radio.group wire:model="kind" :label="__('What is happening?')" variant="cards" class="flex-col">
                    @foreach (SafetyAlertKind::cases() as $option)
                        <flux:radio :value="$option->value" :label="$option->label()" :description="$option->description()" />
                    @endforeach
                </flux:radio.group>

                <flux:textarea wire:model="message" :label="__('Anything to add? (optional)')" rows="2" :placeholder="__('e.g. Flat tyre on the highway near Carcar.')" />

                <p class="text-sm" aria-live="polite">
                    <span x-show="locating" class="text-zinc-500">{{ __('Getting your location…') }}</span>
                    <span x-show="located" x-cloak class="text-emerald-700">{{ __('Your location will be sent.') }}</span>
                    <span x-show="locationFailed" x-cloak class="text-amber-700">
                        {{ $booking->vehicle->gpsDevice ? __('We could not get your phone\'s location, so the car\'s GPS position will be sent.') : __('We could not get your location. Say where you are in the note.') }}
                    </span>
                </p>

                <flux:error name="safety" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" icon="megaphone" data-test="send-safety-alert">{{ __('Send alert') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan
</div>
