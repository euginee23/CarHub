<?php

use App\Actions\Tracking\AnswerTrackerRequest;
use App\Actions\Tracking\AssignTracker;
use App\Actions\Tracking\ResetTrackerPairing;
use App\Enums\TrackerRequestStatus;
use App\Enums\UserRole;
use App\Models\GpsDevice;
use App\Models\TrackerRequest;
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
     * What the administrator typed to find a company in the "give tracker" dialog.
     */
    public string $companySearch = '';

    public ?int $answeringRequestId = null;

    /**
     * "approve" or "decline", for the request open in the answer dialog.
     */
    public string $answerDecision = 'approve';

    public string $answerNote = '';

    /**
     * Rental companies' tracker requests still waiting for an answer, oldest first.
     *
     * @return Collection<int, TrackerRequest>
     */
    #[Computed]
    public function pendingRequests(): Collection
    {
        return TrackerRequest::pending()->with('company')->oldest()->oldest('id')->get();
    }

    /**
     * The tracker request open in the answer dialog.
     */
    #[Computed]
    public function answering(): ?TrackerRequest
    {
        return $this->answeringRequestId === null ? null : TrackerRequest::with('company')->find($this->answeringRequestId);
    }

    /**
     * Open the dialog to approve or decline a rental company's request.
     */
    public function startAnswer(int $requestId, string $decision): void
    {
        $this->answeringRequestId = TrackerRequest::pending()->findOrFail($requestId)->id;
        $this->answerDecision = $decision === 'decline' ? 'decline' : 'approve';
        $this->answerNote = '';
        $this->resetValidation();
        unset($this->answering);

        Flux::modal('answer-tracker-request')->show();
    }

    /**
     * Approve or decline the request open in the dialog, and tell the company.
     */
    public function sendAnswer(AnswerTrackerRequest $answerTrackerRequest): void
    {
        $this->validate(
            ['answerNote' => [$this->answerDecision === 'decline' ? 'required' : 'nullable', 'string', 'max:500']],
            ['answerNote.required' => __('Tell the rental company why.')],
            ['answerNote' => __('note')],
        );

        $request = TrackerRequest::findOrFail($this->answeringRequestId);

        $this->answerDecision === 'decline'
            ? $answerTrackerRequest->decline($request, Auth::user(), $this->answerNote)
            : $answerTrackerRequest->approve($request, Auth::user(), $this->answerNote);

        $approved = $this->answerDecision === 'approve';

        $this->reset(['answeringRequestId', 'answerNote', 'answerDecision']);
        unset($this->pendingRequests, $this->answering);

        Flux::modal('answer-tracker-request')->close();
        Flux::toast(variant: 'success', text: $approved
            ? __('Request approved and :company was told. Give them trackers below with "Give to a company".', ['company' => $request->company->displayName()])
            : __('Request declined and :company was told why.', ['company' => $request->company->displayName()]));
    }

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
        $search = trim($this->companySearch);

        return User::query()
            ->where('role', UserRole::Company)
            ->whereNotNull('company_verified_at')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('company_name', 'like', '%'.$search.'%')
                ->orWhere('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('company_address', 'like', '%'.$search.'%')))
            ->withCount('trackers')
            ->with(['trackerRequests' => fn ($query) => $query
                ->whereIn('status', [TrackerRequestStatus::Pending, TrackerRequestStatus::Approved])
                ->where('created_at', '>=', now()->subDays(30))
                ->latest()])
            ->orderByRaw('coalesce(company_name, name)')
            ->get(['id', 'name', 'company_name', 'email', 'company_address']);
    }

    /**
     * The company chosen in the "give tracker" dialog, shown even when the search hides it.
     */
    #[Computed]
    public function chosenCompany(): ?User
    {
        return $this->companyId === '' ? null : User::find((int) $this->companyId);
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
        $this->companySearch = '';
        $this->resetValidation();
        unset($this->companies, $this->chosenCompany);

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

        $this->reset(['assigningId', 'companyId', 'companySearch']);
        unset($this->trackers, $this->companies, $this->chosenCompany);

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
        @if ($this->pendingRequests->isNotEmpty())
            <section class="space-y-3" data-test="pending-tracker-requests">
                <div>
                    <flux:heading size="lg">{{ __('Tracker requests (:count)', ['count' => $this->pendingRequests->count()]) }}</flux:heading>
                    <flux:text>{{ __('Rental companies asking CarHub for GPS trackers. Approve to tell them they are coming, then give them trackers from the list below.') }}</flux:text>
                </div>

                @foreach ($this->pendingRequests as $trackerRequest)
                    <flux:card wire:key="tracker-request-{{ $trackerRequest->id }}" class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between" data-test="pending-tracker-request">
                        <div class="min-w-0 space-y-1">
                            <p class="font-semibold text-zinc-900">
                                {{ trans_choice(':company asks for :count tracker|:company asks for :count trackers', $trackerRequest->quantity, ['company' => $trackerRequest->company_name ?: $trackerRequest->company->displayName(), 'count' => $trackerRequest->quantity]) }}
                            </p>
                            <p class="text-xs text-zinc-500">{{ __('Asked :time', ['time' => $trackerRequest->created_at?->diffForHumans()]) }} &middot; {{ $trackerRequest->company->email }}@if ($trackerRequest->company->phone) &middot; {{ $trackerRequest->company->phone }}@endif</p>
                            @if ($trackerRequest->company_address)
                                <p class="flex items-start gap-1.5 text-sm text-zinc-700 [overflow-wrap:anywhere]" data-test="tracker-request-address">
                                    <flux:icon.map-pin variant="micro" class="mt-0.5 size-4 shrink-0 text-zinc-400" />
                                    {{ $trackerRequest->company_address }}
                                </p>
                            @endif
                            @php($named = $trackerRequest->vehicles())
                            @if ($named->isNotEmpty())
                                <p class="text-sm text-zinc-600">{{ __('For: :vehicles', ['vehicles' => $named->map(fn ($vehicle) => $vehicle->year.' '.$vehicle->name)->implode(', ')]) }}</p>
                            @endif
                            @if ($trackerRequest->note)
                                <p class="text-sm text-zinc-600">{{ __('Note: :note', ['note' => $trackerRequest->note]) }}</p>
                            @endif
                        </div>
                        <div class="flex shrink-0 flex-wrap gap-2">
                            <flux:button size="sm" variant="primary" icon="check" wire:click="startAnswer({{ $trackerRequest->id }}, 'approve')" data-test="approve-tracker-request">{{ __('Approve') }}</flux:button>
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="startAnswer({{ $trackerRequest->id }}, 'decline')" data-test="decline-tracker-request">{{ __('Decline') }}</flux:button>
                        </div>
                    </flux:card>
                @endforeach
            </section>
        @endif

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

    <flux:modal name="answer-tracker-request" class="md:w-md">
        @if ($this->answering)
            <form wire:submit="sendAnswer" class="space-y-6">
                <div>
                    <flux:heading size="lg">
                        {{ $answerDecision === 'decline'
                            ? __('Decline :company\'s request?', ['company' => $this->answering->company->displayName()])
                            : trans_choice('Approve :count tracker for :company?|Approve :count trackers for :company?', $this->answering->quantity, ['count' => $this->answering->quantity, 'company' => $this->answering->company->displayName()]) }}
                    </flux:heading>
                    <flux:text class="mt-2">
                        {{ $answerDecision === 'decline'
                            ? __('The company is told why and can ask again.')
                            : __('The company is told the trackers are coming. Give them out afterwards with "Give to a company" on each tracker.') }}
                    </flux:text>
                </div>
                <flux:textarea
                    wire:model="answerNote"
                    :label="$answerDecision === 'decline' ? __('Reason (the company sees this)') : __('Note for the company (optional)')"
                    rows="3"
                    :placeholder="$answerDecision === 'decline' ? __('e.g. No trackers in stock until January.') : __('e.g. We will fit them at your garage on Monday.')"
                    data-test="tracker-answer-note"
                />
                <flux:error name="request" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" :variant="$answerDecision === 'decline' ? 'danger' : 'primary'" data-test="confirm-tracker-answer">
                        {{ $answerDecision === 'decline' ? __('Decline request') : __('Approve request') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="assign-tracker" class="w-full md:w-md">
        <form wire:submit="assignToCompany" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Give this tracker to a rental company') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The company sees it under Your trackers and fits it to one of its vehicles. Giving it to another company takes it off its current vehicle.') }}</flux:text>
            </div>
            <div class="space-y-3">
                <div class="flex items-baseline justify-between gap-3">
                    <flux:label>{{ __('Rental company') }}</flux:label>
                    @if ($this->chosenCompany)
                        <span class="min-w-0 truncate text-sm text-zinc-500" data-test="chosen-company">{{ __('Chosen: :company', ['company' => $this->chosenCompany->displayName()]) }}</span>
                    @endif
                </div>

                <flux:input
                    wire:model.live.debounce.250ms="companySearch"
                    icon="magnifying-glass"
                    :placeholder="__('Search a company')"
                    clearable
                    autocomplete="off"
                    data-test="company-search"
                />

                <div class="max-h-72 divide-y divide-zinc-100 overflow-y-auto rounded-xl border border-zinc-200" role="radiogroup" aria-label="{{ __('Rental company') }}">
                    @forelse ($this->companies as $company)
                        @php($recentRequest = $company->trackerRequests->first())
                        <label
                            wire:key="company-option-{{ $company->id }}"
                            @class([
                                'flex cursor-pointer items-start gap-3 px-3.5 py-3 transition hover:bg-zinc-50',
                                'bg-brand-50/60' => $companyId === (string) $company->id,
                            ])
                            data-test="company-option"
                        >
                            <input type="radio" wire:model.live="companyId" value="{{ $company->id }}" class="mt-1 size-4 shrink-0 accent-brand-600" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-zinc-900">{{ $company->displayName() }}</span>
                                <span class="block truncate text-xs text-zinc-500">
                                    {{ $company->email }} &middot; {{ trans_choice('{0} no trackers yet|{1} :count tracker|[2,*] :count trackers', $company->trackers_count, ['count' => $company->trackers_count]) }}
                                </span>
                                @if ($company->company_address)
                                    <span class="block truncate text-xs text-zinc-400">{{ $company->company_address }}</span>
                                @endif
                            </span>
                            @if ($recentRequest)
                                <flux:badge size="sm" :color="$recentRequest->isPending() ? 'amber' : 'green'" class="shrink-0">
                                    {{ $recentRequest->isPending()
                                        ? trans_choice('Asked for :count|Asked for :count', $recentRequest->quantity, ['count' => $recentRequest->quantity])
                                        : trans_choice('Approved :count|Approved :count', $recentRequest->quantity, ['count' => $recentRequest->quantity]) }}
                                </flux:badge>
                            @endif
                        </label>
                    @empty
                        <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('No verified rental company matches “:search”.', ['search' => $companySearch]) }}</p>
                    @endforelse
                </div>

                <flux:error name="companyId" />
                <flux:error name="company" />
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Give tracker') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
