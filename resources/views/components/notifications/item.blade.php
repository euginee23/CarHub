{{-- One notification as the bell and the notifications page show it. Tapping it
     calls the surrounding component's open() action. --}}
@props([
    'notification',
    'shown',
    'timestamp' => null,
])

@php
    $unread = $notification->read_at === null;
    $tones = [
        'brand' => ['icon' => 'bg-brand-100 text-brand-700', 'chip' => 'bg-brand-50 text-brand-700 ring-brand-200', 'action' => 'bg-brand-600 text-white group-hover:bg-brand-700'],
        'amber' => ['icon' => 'bg-amber-100 text-amber-700', 'chip' => 'bg-amber-50 text-amber-800 ring-amber-200', 'action' => 'bg-amber-500 text-white group-hover:bg-amber-600'],
        'emerald' => ['icon' => 'bg-emerald-100 text-emerald-700', 'chip' => 'bg-emerald-50 text-emerald-700 ring-emerald-200', 'action' => 'bg-emerald-600 text-white group-hover:bg-emerald-700'],
        'red' => ['icon' => 'bg-red-100 text-red-700', 'chip' => 'bg-red-50 text-red-700 ring-red-200', 'action' => 'bg-red-600 text-white group-hover:bg-red-700'],
        'zinc' => ['icon' => 'bg-zinc-100 text-zinc-500', 'chip' => 'bg-zinc-50 text-zinc-600 ring-zinc-200', 'action' => 'bg-zinc-100 text-zinc-700 group-hover:bg-zinc-200'],
    ];
    $tone = $tones[$shown['tone']] ?? $tones['brand'];
@endphp

<button
    type="button"
    wire:key="notification-{{ $notification->id }}"
    wire:click="open('{{ $notification->id }}')"
    {{ $attributes->class([
        'group flex w-full items-start gap-3 px-4 py-3.5 text-start transition hover:bg-zinc-50 data-loading:opacity-60',
        'bg-brand-50/50' => $unread,
    ]) }}
    data-test="notification"
>
    <span @class(['relative mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-full', $tone['icon']])>
        <flux:icon :name="$shown['icon']" variant="mini" class="size-5" />
        @if ($unread)
            <span class="absolute -end-0.5 -top-0.5 size-3 rounded-full bg-brand-600 ring-2 ring-white" aria-hidden="true"></span>
        @endif
    </span>

    <span class="min-w-0 flex-1">
        <span class="flex items-start justify-between gap-2">
            <span @class(['text-sm text-zinc-900', 'font-bold' => $unread, 'font-semibold' => ! $unread])>{{ $notification->data['title'] ?? __('Update') }}</span>
            <span class="mt-0.5 shrink-0 text-xs text-zinc-400" title="{{ $notification->created_at->format('M j, Y g:i A') }}">{{ $timestamp ?? $notification->created_at->diffForHumans(short: true) }}</span>
        </span>
        <span class="mt-0.5 block text-sm leading-snug text-zinc-600">{{ $notification->data['body'] ?? '' }}</span>

        <span class="mt-2.5 flex flex-wrap items-center gap-2">
            <span @class(['inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition', $tone['action']])>
                {{ $shown['action'] }}
                <flux:icon.arrow-right variant="micro" class="size-3.5 transition group-hover:translate-x-0.5" />
            </span>
            @if ($shown['chip'])
                <span @class(['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.7rem] font-semibold ring-1', $tone['chip']])>
                    @if ($shown['chip'] === __('Needs your answer') || $shown['chip'] === __('Action needed'))
                        <span class="size-1.5 rounded-full bg-current motion-safe:animate-pulse" aria-hidden="true"></span>
                    @endif
                    {{ $shown['chip'] }}
                </span>
            @endif
        </span>
    </span>
</button>
