<?php

use App\Models\GpsDevice;
use App\Support\TrackerRequestLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public GpsDevice $device;

    /**
     * Admins and the rental company the tracker was given to.
     */
    public function mount(): void
    {
        Gate::authorize('view', $this->device);
    }

    /**
     * What the tracker sent recently, oldest first, as terminal lines.
     *
     * @return array<int, array{time: string, status: int, error: string|null, fix: bool|null, lat: float|null, lng: float|null, satellites: int|null, battery: int|null, signal: int|null}>
     */
    #[Computed]
    public function lines(): array
    {
        return collect(TrackerRequestLog::for($this->device))
            ->reverse()
            ->map(fn (array $entry) => [
                'time' => CarbonImmutable::parse($entry['at'])->setTimezone(now()->getTimezone())->format('H:i:s'),
                'status' => $entry['status'],
                'error' => $entry['error'],
                'fix' => $entry['fix'] ?? null,
                'lat' => $entry['lat'],
                'lng' => $entry['lng'],
                'satellites' => $entry['satellites'] ?? null,
                'battery' => $entry['battery'] ?? null,
                'signal' => $entry['signal'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * The recent fixes as [lat, lng] pairs, oldest first, drawn as a short trail.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    #[Computed]
    public function trail(): array
    {
        return collect($this->lines)
            ->filter(fn (array $line) => $line['lat'] !== null && $line['lng'] !== null)
            ->map(fn (array $line) => [(float) $line['lat'], (float) $line['lng']])
            ->values()
            ->all();
    }

    /**
     * The tracker's last known position for the map marker; greyed out without a live fix.
     *
     * @return array{lat: float, lng: float, label: string, stale: bool}|null
     */
    #[Computed]
    public function latest(): ?array
    {
        if (! $this->device->hasPosition()) {
            return null;
        }

        return [
            'lat' => (float) $this->device->last_latitude,
            'lng' => (float) $this->device->last_longitude,
            'label' => $this->device->last_fix_at
                ? __(':tracker · fix at :time', ['tracker' => $this->device->displayName(), 'time' => $this->device->last_fix_at->format('g:i:s A')])
                : $this->device->displayName(),
            'stale' => ! $this->device->hasFix(),
        ];
    }

    /**
     * Polled every 5 seconds: reload the tracker and move the marker.
     */
    public function refreshMonitor(): void
    {
        $this->device->refresh();
        unset($this->lines, $this->trail, $this->latest);

        $this->dispatch('tracker-updated', tracker: $this->device->id, points: $this->trail, latest: $this->latest);
    }
}; ?>

<div wire:poll.5s="refreshMonitor" class="space-y-6">
    @php
        $online = $device->isOnline();
        $fixed = $device->hasFix();
    @endphp

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-dashboard.stat
            :label="__('Connection')"
            :value="$online ? __('Online') : __('Offline')"
            :hint="$device->last_seen_at ? __('Last report :time', ['time' => $device->last_seen_at->diffForHumans()]) : __('Never connected')"
            size="sm"
            data-test="tracker-connection"
        />
        <x-dashboard.stat
            :label="__('GPS')"
            :value="! $online || $device->gps_fix === null ? '—' : ($fixed ? __('Fixed') : __('Searching'))"
            :hint="$device->satellites !== null ? trans_choice(':count satellite|:count satellites', $device->satellites).($device->hdop !== null && $fixed ? ' · HDOP '.number_format($device->hdop, 1) : '') : null"
            size="sm"
            data-test="tracker-gps"
        />
        <x-dashboard.stat
            :label="__('Battery')"
            :value="$device->battery_percent !== null ? $device->battery_percent.'%' : '—'"
            :hint="$device->battery_percent === null ? __('No battery reading') : null"
            size="sm"
        />
        <x-dashboard.stat
            :label="__('Signal')"
            :value="$device->signal_dbm ? $device->signal_dbm.' dBm' : '—'"
            :hint="collect([$device->signalQuality(), $device->network])->filter()->implode(' · ') ?: null"
            size="sm"
        />
    </div>

    @if ($device->last_seen_at === null)
        <flux:callout icon="signal" :heading="__('Waiting for this tracker to connect.')">
            <flux:callout.text>{{ __('Its status and position will appear here as soon as it reports in.') }}</flux:callout.text>
        </flux:callout>
    @elseif (! $online)
        <flux:callout variant="warning" icon="signal-slash" :heading="__('The tracker has not reported for over a minute.')">
            <flux:callout.text>{{ __('It may be switched off or out of mobile signal. The map shows its last known position.') }}</flux:callout.text>
        </flux:callout>
    @elseif (! $fixed)
        <flux:callout icon="magnifying-glass" :heading="__('The tracker is online and searching for GPS satellites.')">
            <flux:callout.text>{{ $this->latest ? __('The map shows its last known position until it has a fix again.') : __('It will appear on the map as soon as its GPS has a fix. Outdoors with a clear view of the sky this takes under a minute.') }}</flux:callout.text>
        </flux:callout>
    @endif

    <div class="grid gap-6 lg:grid-cols-[3fr_2fr]">
        <div class="space-y-2">
            <div
                wire:ignore
                x-data="trackingMap({ points: @js($this->trail), latest: @js($this->latest) })"
                x-on:tracker-updated.window="$event.detail.tracker === @js($device->id) && update($event.detail)"
                class="overflow-hidden rounded-2xl border border-zinc-200 bg-white"
            >
                <div x-ref="map" class="z-0 h-96 w-full lg:h-[28rem]"></div>
            </div>
            <p class="text-sm text-zinc-600" data-test="tracker-position">
                @if ($this->latest)
                    <span class="font-mono">{{ number_format($this->latest['lat'], 6) }}, {{ number_format($this->latest['lng'], 6) }}</span>
                    @if ($device->last_fix_at)
                        <span class="text-zinc-400">&middot; {{ $fixed ? __('live') : __('last fix :time', ['time' => $device->last_fix_at->diffForHumans()]) }}</span>
                    @endif
                @else
                    {{ __('No position yet.') }}
                @endif
            </p>
        </div>

        <div class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-zinc-800 bg-zinc-950">
            <div class="flex items-center justify-between border-b border-zinc-800 px-4 py-2">
                <span class="font-mono text-xs text-zinc-400">{{ $device->imei ? 'IMEI '.$device->imei : $device->displayName() }}</span>
                <span @class(['inline-flex items-center gap-1.5 font-mono text-xs', 'text-green-400' => $online, 'text-zinc-500' => ! $online])>
                    <span @class(['size-1.5 rounded-full', 'animate-pulse bg-green-400' => $online, 'bg-zinc-600' => ! $online])></span>
                    {{ $online ? 'live' : 'offline' }}
                </span>
            </div>
            <div
                x-data="{ stickToBottom: true }"
                x-init="$el.scrollTop = $el.scrollHeight"
                x-on:scroll="stickToBottom = $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 24"
                x-on:tracker-updated.window="setTimeout(() => { if (stickToBottom) $el.scrollTop = $el.scrollHeight }, 50)"
                class="h-96 overflow-auto px-4 py-3 font-mono text-xs/5 lg:h-[28rem]"
                data-test="tracker-terminal"
            >
                @forelse ($this->lines as $line)
                    <div wire:key="line-{{ $loop->index }}-{{ $line['time'] }}" class="whitespace-nowrap text-zinc-300">
                        <span class="text-zinc-500">{{ $line['time'] }}</span>
                        @if ($line['status'] >= 300)
                            <span class="text-red-400">ERROR {{ $line['status'] }}</span>
                            <span class="whitespace-normal text-red-300">{{ $line['error'] }}</span>
                        @else
                            @if ($line['fix'])
                                <span class="text-green-400">FIX</span>
                                <span>lat {{ number_format((float) $line['lat'], 6) }} lng {{ number_format((float) $line['lng'], 6) }}</span>
                            @else
                                <span class="text-amber-400">NO FIX</span>
                            @endif
                            @if ($line['satellites'] !== null)
                                <span class="text-zinc-400">sats {{ $line['satellites'] }}</span>
                            @endif
                            @if ($line['battery'] !== null)
                                <span class="text-zinc-400">bat {{ $line['battery'] }}%</span>
                            @endif
                            @if ($line['signal'] !== null)
                                <span class="text-zinc-400">sig {{ $line['signal'] }} dBm</span>
                            @endif
                        @endif
                    </div>
                @empty
                    <p class="text-zinc-500">{{ __('Waiting for data…') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
