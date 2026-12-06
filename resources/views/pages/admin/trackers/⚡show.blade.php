<?php

use App\Models\GpsDevice;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tracker')] class extends Component {
    #[Locked]
    public GpsDevice $tracker;

    public function mount(): void
    {
        $this->tracker->load(['company', 'vehicle']);
    }
}; ?>

<div>
    <x-app.page-header
        :title="$tracker->displayName()"
        :description="collect([
            $tracker->imei ? 'IMEI '.$tracker->imei : null,
            $tracker->company ? __('Given to :company', ['company' => $tracker->company->displayName()]) : __('Not given to a rental company'),
            $tracker->vehicle ? __('assigned to the :year :vehicle', ['year' => $tracker->vehicle->year, 'vehicle' => $tracker->vehicle->name]) : __('not assigned to a vehicle'),
        ])->filter()->implode(' · ')"
        :back="route('admin.trackers.index')"
        :back-label="__('Trackers')"
    />

    <x-app.content>
        <livewire:tracking.tracker-monitor :device="$tracker" />
    </x-app.content>
</div>
