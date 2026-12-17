<?php

use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('ID verification')] class extends Component {
    /**
     * Re-render once the renter's details or IDs change, so the way to the
     * dashboard appears as soon as everything is in place. The forms below have
     * fixed keys so this refresh keeps them as they are instead of starting them
     * over, which would wipe the "ID uploaded" notice.
     */
    #[On('renter-profile-updated')]
    #[On('identity-documents-updated')]
    public function refreshSetup(): void
    {
        //
    }
}; ?>

<div>
    <x-app.page-header :title="__('Set up your renter account')" :description="__('Fill in your details, scan two government IDs, and take a selfie holding one. An administrator approves your IDs before you can rent, and the approval covers every booking.')" />

    <x-app.content width="3xl" class="space-y-6">
        <flux:card>
            <livewire:identity.profile-setup wire:key="renter-profile-setup" />
        </flux:card>

        <flux:card>
            <livewire:identity.id-documents wire:key="renter-id-documents" />
        </flux:card>

        @if (auth()->user()->isReadyToRent())
            <div class="flex justify-end">
                <flux:button variant="primary" :href="route('renter.dashboard')" wire:navigate>{{ __('Go to your dashboard') }}</flux:button>
            </div>
        @elseif (auth()->user()->hasVerifiedIdentity())
            <flux:callout icon="information-circle" :heading="__('Fill in your details to start renting')" data-test="profile-needed">
                <flux:callout.text>{{ __('Your IDs are verified. Add your address, birthdate, and an emergency contact above, then you can book.') }}</flux:callout.text>
            </flux:callout>
        @endif
    </x-app.content>
</div>
