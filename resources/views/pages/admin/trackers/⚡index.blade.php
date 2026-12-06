<?php

use App\Actions\Tracking\AssignTracker;
use App\Actions\Tracking\ResetTrackerPairing;
use App\Enums\UserRole;
use App\Models\GpsDevice;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Trackers')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    /**
     * "online", "unassigned" (not given to a company yet), or "" for all.
     */
    #[Url(except: '')]
    public string $show = '';

    public ?int $assigningId = null;

    public string $companyId = '';

    /**
     * Every tracker matching the filters, newest first, so a tracker that just
     * enrolled appears at the top.
     *
     * @return LengthAwarePaginator<int, GpsDevice>
     */
    #[Computed]
    public function trackers(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return GpsDevice::query()
            ->with(['company', 'vehicle'])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('imei', 'like', '%'.$search.'%')
                ->orWhere('label', 'like', '%'.$search.'%')
                ->orWhereHas('company', fn (Builder $query) => $query->where('company_name', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%'))))
            ->when($this->show === 'online', fn (Builder $query) => $query->where('last_seen_at', '>', now()->subSeconds(GpsDevice::ONLINE_SECONDS)))
            ->when($this->show === 'unassigned', fn (Builder $query) => $query->whereNull('company_id'))
            ->latest()
            ->latest('id')
            ->paginate(20);
    }

    /**
     * The verified rental companies a tracker can be given to.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function companies(): Collection
    {
        return User::query()
            ->where('role', UserRole::Company)
            ->whereNotNull('company_verified_at')
            ->orderByRaw('coalesce(company_name, name)')
            ->get(['id', 'name', 'company_name']);
    }

    /**
     * How many trackers are reporting right now.
     */
    #[Computed]
    public function onlineCount(): int
    {
        return GpsDevice::where('last_seen_at', '>', now()->subSeconds(GpsDevice::ONLINE_SECONDS))->count();
    }

    /**
     * Go back to the first page whenever the filters change.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'show'], true)) {
            $this->resetPage();
        }
    }

    /**
     * Open the dialog for giving a tracker to a rental company.
     */
    public function startAssigning(int $trackerId): void
    {
        $tracker = GpsDevice::findOrFail($trackerId);

        $this->assigningId = $tracker->id;
        $this->companyId = (string) ($tracker->company_id ?? '');
        $this->resetValidation();

        Flux::modal('assign-tracker')->show();
    }

    /**
     * Give the tracker open in the dialog to the chosen rental company.
     */
    public function assignToCompany(AssignTracker $assignTracker): void
    {
        $this->validate(['companyId' => ['required', 'integer']], ['companyId.required' => __('Choose a rental company.')]);

        $tracker = GpsDevice::findOrFail($this->assigningId);
        $assignTracker->toCompany($tracker, User::findOrFail((int) $this->companyId), Auth::user());

        $this->reset(['assigningId', 'companyId']);
        unset($this->trackers);

        Flux::modal('assign-tracker')->close();
        Flux::toast(variant: 'success', text: __('Tracker given to :company. They can now fit it to one of their vehicles.', ['company' => $tracker->company?->displayName()]));
    }

    /**
     * Take a tracker back from its rental company; it also comes off its vehicle.
     */
    public function takeBack(int $trackerId, AssignTracker $assignTracker): void
    {
        $assignTracker->toCompany(GpsDevice::findOrFail($trackerId), null, Auth::user());

        unset($this->trackers);

        Flux::toast(text: __('Tracker taken back. It is no longer fitted to any vehicle.'));
    }

    /**
     * Let an enrolled tracker enroll again with a fresh token.
     */
    public function resetPairing(int $trackerId, ResetTrackerPairing $resetTrackerPairing): void
    {
        $tracker = GpsDevice::whereNotNull('imei')->findOrFail($trackerId);

        $resetTrackerPairing->handle($tracker, Auth::user());

        unset($this->trackers);

        Flux::toast(text: __('Pairing reset. The tracker will enroll again with a new token on its next report.'));
    }
}; ?>

<div>
    <x-app.page-header :title="__('Trackers')" :description="__('Every GPS tracker that has connected to CarHub. New trackers appear here by themselves the first time they get online; give each one to a rental company, which fits it to a vehicle.')" />

    <x-app.content class="space-y-6">
        <div class="grid gap-4 sm:grid-cols-[1fr_14rem]">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by IMEI, name, or rental company')" clearable />
            <flux:select wire:model.live="show">
                <flux:select.option value="">{{ __('All trackers') }}</flux:select.option>
                <flux:select.option value="online">{{ __('Online now') }}</flux:select.option>
                <flux:select.option value="unassigned">{{ __('Not given to a company') }}</flux:select.option>
            </flux:select>
        </div>

        <div wire:poll.5s class="space-y-3">
            <p class="text-sm text-zinc-500">
                {{ trans_choice('{0} No trackers online|{1} :count tracker online|[2,*] :count trackers online', $this->onlineCount, ['count' => $this->onlineCount]) }}
                &middot; {{ __('Refreshes every 5 seconds.') }}
            </p>

            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white px-4 sm:px-6">
                <flux:table :paginate="$this->trackers">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Tracker') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column>{{ __('Battery') }}</flux:table.column>
                        <flux:table.column>{{ __('Signal') }}</flux:table.column>
                        <flux:table.column>{{ __('Rental company') }}</flux:table.column>
                        <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                        <flux:table.column></flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($this->trackers as $tracker)
                            <flux:table.row :key="$tracker->id">
                                <flux:table.cell>
                                    <a href="{{ route('admin.trackers.show', $tracker) }}" wire:navigate class="font-medium text-zinc-900 hover:text-brand-700">{{ $tracker->displayName() }}</a>
                                    <div class="text-xs text-zinc-500">
                                        @if ($tracker->imei)
                                            <span class="font-mono">{{ $tracker->imei }}</span>
                                            @if ($tracker->firmware) &middot; v{{ $tracker->firmware }} @endif
                                        @else
                                            {{ __('Paired from the vehicle page') }}
                                        @endif
                                        @if ($tracker->imei && $tracker->token_hash === null)
                                            &middot; <span class="text-amber-700">{{ __('waiting to enroll again') }}</span>
                                        @endif
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <x-tracking.status-badges :device="$tracker" />
                                    <div class="mt-1 text-xs text-zinc-500">
                                        {{ $tracker->last_seen_at ? __('Last report :time', ['time' => $tracker->last_seen_at->diffForHumans()]) : __('Never reported') }}
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell class="text-zinc-700">{{ $tracker->battery_percent !== null ? $tracker->battery_percent.'%' : '—' }}</flux:table.cell>
                                <flux:table.cell class="text-zinc-700">{{ $tracker->signal_dbm ? $tracker->signal_dbm.' dBm' : '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($tracker->company)
                                        <span class="text-zinc-900">{{ $tracker->company->displayName() }}</span>
                                    @else
                                        <flux:badge size="sm" color="amber">{{ __('Not given out') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($tracker->vehicle)
                                        <flux:badge size="sm" color="green">{{ __('Assigned') }}</flux:badge>
                                        <div class="mt-1 text-xs text-zinc-600">{{ $tracker->vehicle->year }} {{ $tracker->vehicle->name }}</div>
                                    @else
                                        <flux:badge size="sm" color="zinc">{{ __('Not assigned') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="flex justify-end gap-2">
                                        <flux:button size="sm" :href="route('admin.trackers.show', $tracker)" wire:navigate icon="map-pin">{{ __('Live') }}</flux:button>
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button size="sm" icon="ellipsis-horizontal" :aria-label="__('More actions')" />
                                            <flux:menu>
                                                <flux:menu.item wire:click="startAssigning({{ $tracker->id }})" icon="building-office">
                                                    {{ $tracker->company ? __('Give to another company') : __('Give to a company') }}
                                                </flux:menu.item>
                                                @if ($tracker->company)
                                                    <flux:menu.item wire:click="takeBack({{ $tracker->id }})" wire:confirm="{{ __('Take this tracker back from :company? It also comes off its vehicle.', ['company' => $tracker->company->displayName()]) }}" icon="arrow-uturn-left">
                                                        {{ __('Take back') }}
                                                    </flux:menu.item>
                                                @endif
                                                @if ($tracker->imei && $tracker->token_hash !== null)
                                                    <flux:menu.item wire:click="resetPairing({{ $tracker->id }})" wire:confirm="{{ __('Reset this tracker\'s pairing? Its token stops working and it enrolls again with a new one on its next report.') }}" icon="arrow-path">
                                                        {{ __('Reset pairing') }}
                                                    </flux:menu.item>
                                                @endif
                                            </flux:menu>
                                        </flux:dropdown>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="7" class="py-10 text-center text-zinc-500">
                                    {{ $search !== '' || $show !== '' ? __('No trackers match these filters.') : __('No trackers yet. Switch one on and it will appear here once it gets online.') }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>
        </div>
    </x-app.content>

    <flux:modal name="assign-tracker" class="md:w-md">
        <form wire:submit="assignToCompany" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Give this tracker to a rental company') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The company sees it under Your trackers and fits it to one of its vehicles. Giving it to another company takes it off its current vehicle.') }}</flux:text>
            </div>
            <flux:select wire:model="companyId" :label="__('Rental company')" :placeholder="__('Choose a company…')">
                @foreach ($this->companies as $company)
                    <flux:select.option :value="$company->id">{{ $company->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="company" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Give tracker') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
