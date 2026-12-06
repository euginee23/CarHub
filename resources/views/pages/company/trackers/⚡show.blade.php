<?php

use App\Models\GpsDevice;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tracker')] class extends Component {
    #[Locked]
    public GpsDevice $tracker;

    /**
     * Only the rental company the tracker was given to.
     */
    public function mount(): void
    {
        Gate::authorize('update', $this->tracker);

        $this->tracker->load('vehicle');
    }
}; ?>

<div>
    <x-app.page-header
        :title="$tracker->displayName()"
        :description="$tracker->vehicle ? __('Fitted to your :year :vehicle', ['year' => $tracker->vehicle->year, 'vehicle' => $tracker->vehicle->name]) : __('Not fitted to a vehicle yet')"
        :back="route('company.trackers.index')"
        :back-label="__('Your trackers')"
    />

    <x-app.content>
        <livewire:tracking.tracker-monitor :device="$tracker" />
    </x-app.content>
</div>
