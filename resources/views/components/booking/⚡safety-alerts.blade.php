<?php

use App\Actions\Bookings\ResolveSafetyAlert;
use App\Models\Booking;
use App\Models\SafetyAlert;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Booking $booking;

    /**
     * How each alert was handled, keyed by alert ID.
     *
     * @var array<int, string>
     */
    public array $notes = [];

    /**
     * The renter's help requests on this booking, newest first.
     *
     * @return Collection<int, SafetyAlert>
     */
    #[Computed]
    public function alerts(): Collection
    {
        return $this->booking->safetyAlerts()->with(['user', 'resolver'])->get();
    }

    /**
     * Record that the renter got the help they needed.
     */
    public function resolveAlert(int $alertId, ResolveSafetyAlert $resolveSafetyAlert): void
    {
        Gate::authorize('view', $this->booking);

        $alert = $this->booking->safetyAlerts()->findOrFail($alertId);

        $this->validate(["notes.$alertId" => ['nullable', 'string', 'max:500']], [], ["notes.$alertId" => __('note')]);

        $resolveSafetyAlert->handle($alert, Auth::user(), filled($this->notes[$alertId] ?? null) ? trim($this->notes[$alertId]) : null);

        unset($this->notes[$alertId], $this->alerts);

        Flux::toast(variant: 'success', text: __('Help request marked as handled.'));
    }
}; ?>

<div>
    @if ($this->alerts->isNotEmpty())
        <flux:card class="space-y-4 border-red-300" data-test="safety-alerts">
            <flux:heading size="lg" class="flex items-center gap-2">
                <flux:icon.lifebuoy class="size-5 text-red-600" />
                {{ __('Help requests from the renter') }}
            </flux:heading>

            @foreach ($this->alerts as $alert)
                <div wire:key="safety-alert-{{ $alert->id }}" @class([
                    'space-y-3 rounded-lg border p-4',
                    'border-red-200 bg-red-50/60' => $alert->isOpen(),
                    'border-zinc-200' => ! $alert->isOpen(),
                ])>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <flux:badge size="sm" :color="$alert->kind->color()">{{ $alert->kind->label() }}</flux:badge>
                            <flux:text class="text-sm">{{ $alert->created_at->format('M j, g:i A') }}</flux:text>
                        </div>
                        @if ($alert->isOpen())
                            <flux:badge size="sm" color="red">{{ __('Open') }}</flux:badge>
                        @else
                            <flux:badge size="sm" color="green">{{ __('Handled') }}</flux:badge>
                        @endif
                    </div>

                    @if ($alert->message)
                        <flux:text>&ldquo;{{ $alert->message }}&rdquo;</flux:text>
                    @endif

                    <dl class="grid gap-2 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Renter') }}</dt>
                            <dd class="mt-0.5 text-zinc-900">
                                {{ $alert->user->name }}
                                @if ($alert->user->phone)
                                    &middot; <a href="tel:{{ $alert->user->phone }}" class="font-semibold text-brand-600 underline">{{ $alert->user->phone }}</a>
                                @endif
                            </dd>
                        </div>
                        @if ($alert->user->emergency_contact_phone)
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Emergency contact') }}</dt>
                                <dd class="mt-0.5 text-zinc-900">
                                    {{ $alert->user->emergency_contact_name }}
                                    @if ($alert->user->emergency_contact_relationship)
                                        ({{ $alert->user->emergency_contact_relationship }})
                                    @endif
                                    &middot; <a href="tel:{{ $alert->user->emergency_contact_phone }}" class="font-semibold text-brand-600 underline">{{ $alert->user->emergency_contact_phone }}</a>
                                </dd>
                            </div>
                        @endif
                        <div class="sm:col-span-2">
                            <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('Location') }}</dt>
                            <dd class="mt-0.5 text-zinc-900">
                                @if ($alert->hasLocation())
                                    <a href="{{ $alert->mapUrl() }}" target="_blank" class="font-semibold text-brand-600 underline" data-test="safety-alert-map">{{ __('Open in maps') }}</a>
                                    <span class="text-zinc-500">
                                        {{ $alert->location_source === SafetyAlert::SOURCE_PHONE ? __('(from the renter\'s phone)') : __('(from the car\'s GPS tracker)') }}
                                    </span>
                                @else
                                    <span class="text-zinc-500">{{ __('Not available. Call the renter.') }}</span>
                                @endif
                            </dd>
                        </div>
                    </dl>

                    @if ($alert->isOpen())
                        <form wire:submit="resolveAlert({{ $alert->id }})" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                            <div class="min-w-0 flex-1">
                                <flux:input wire:model="notes.{{ $alert->id }}" :label="__('How was it handled? (optional)')" :placeholder="__('e.g. Sent a mechanic; tyre replaced.')" />
                            </div>
                            <flux:button type="submit" variant="primary" data-test="resolve-safety-alert">{{ __('Mark as handled') }}</flux:button>
                        </form>
                        <flux:error name="safety" />
                    @else
                        <flux:text class="text-sm">
                            {{ __('Handled by :name, :time.', ['name' => $alert->resolver?->name ?? __('someone'), 'time' => $alert->resolved_at->format('M j, g:i A')]) }}
                            @if ($alert->resolution_note)
                                &ldquo;{{ $alert->resolution_note }}&rdquo;
                            @endif
                        </flux:text>
                    @endif
                </div>
            @endforeach
        </flux:card>
    @endif
</div>
