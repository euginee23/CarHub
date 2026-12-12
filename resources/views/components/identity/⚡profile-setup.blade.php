<?php

use App\Livewire\Forms\RenterProfileForm;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public RenterProfileForm $form;

    /**
     * Whether the details form is open: always while something is missing.
     */
    public bool $editing = false;

    /**
     * Start from what the renter already has on file.
     */
    public function mount(): void
    {
        $this->form->fillFromUser(Auth::user());
        $this->editing = ! Auth::user()->hasCompleteRenterProfile();
    }

    /**
     * Save the renter's details.
     */
    public function saveProfile(): void
    {
        $this->form->validate();

        Auth::user()->update([
            'phone' => $this->form->phone,
            'address' => trim($this->form->address),
            'birthdate' => $this->form->birthdate,
            'emergency_contact_name' => trim($this->form->emergency_contact_name),
            'emergency_contact_phone' => $this->form->emergency_contact_phone,
            'emergency_contact_relationship' => trim($this->form->emergency_contact_relationship),
        ]);

        $this->editing = false;

        Flux::toast(variant: 'success', text: __('Your details are saved.'));

        $this->dispatch('renter-profile-updated');
    }
}; ?>

<div data-test="profile-setup">
    @if ($editing)
        <form wire:submit="saveProfile" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Your details') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Rental companies need to know how to reach you, and CarHub needs someone to call if something happens on a trip. Renters must be 18 or older.') }}</flux:text>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="form.phone" :label="__('Mobile number')" type="tel" autocomplete="tel" placeholder="09171234567" />
                <flux:input wire:model="form.birthdate" :label="__('Birthdate')" type="date" autocomplete="bday" max="{{ now()->subYears(18)->toDateString() }}" />
            </div>

            <flux:input wire:model="form.address" :label="__('Home address')" autocomplete="street-address" :placeholder="__('House no., street, barangay, city')" />

            <div class="space-y-4 rounded-xl border border-zinc-200 p-4">
                <div>
                    <flux:heading size="sm">{{ __('Emergency contact') }}</flux:heading>
                    <flux:text class="text-xs">{{ __('Someone we can call if you have an accident or use the SOS button on a trip.') }}</flux:text>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="form.emergency_contact_name" :label="__('Name')" autocomplete="off" />
                    <flux:input wire:model="form.emergency_contact_relationship" :label="__('Relationship')" :placeholder="__('e.g. Mother, Spouse')" autocomplete="off" />
                </div>
                <flux:input wire:model="form.emergency_contact_phone" :label="__('Their mobile number')" type="tel" placeholder="09181234567" autocomplete="off" />
            </div>

            <flux:button type="submit" variant="primary" data-test="save-profile">{{ __('Save details') }}</flux:button>
        </form>
    @else
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <flux:heading class="flex items-center gap-2">
                    <flux:icon.check-circle variant="mini" class="size-5 text-emerald-600" />
                    {{ __('Your details') }}
                </flux:heading>
                <flux:text class="mt-1 text-sm">
                    {{ auth()->user()->phone }} &middot; {{ auth()->user()->address }}
                </flux:text>
                <flux:text class="text-sm">
                    {{ __('Emergency contact: :name (:relationship), :phone', ['name' => auth()->user()->emergency_contact_name, 'relationship' => auth()->user()->emergency_contact_relationship, 'phone' => auth()->user()->emergency_contact_phone]) }}
                </flux:text>
            </div>
            <flux:button size="sm" variant="ghost" wire:click="$set('editing', true)">{{ __('Edit') }}</flux:button>
        </div>
    @endif
</div>
