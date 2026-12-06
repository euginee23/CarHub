{{-- A tracker's connection and GPS state as two badges, for tracker lists. --}}
@props(['device'])

<div {{ $attributes->class('flex flex-wrap items-center gap-1.5') }}>
    @if ($device->isOnline())
        <flux:badge size="sm" color="green" icon="signal">{{ __('Online') }}</flux:badge>
        @if ($device->gps_fix === true)
            <flux:badge size="sm" color="blue" icon="map-pin">{{ __('GPS fixed') }}</flux:badge>
        @elseif ($device->gps_fix === false)
            <flux:badge size="sm" color="amber" icon="magnifying-glass">{{ __('No GPS fix') }}</flux:badge>
        @endif
    @else
        <flux:badge size="sm" color="zinc" icon="signal-slash">{{ __('Offline') }}</flux:badge>
    @endif
</div>
