{{-- A headline number on a dashboard, optionally with a call to action ("Answer now →"). --}}
@props([
    'label',
    'value',
    'hint' => null,
    'href' => null,
    'tone' => 'default',
    'size' => 'lg',
    'cta' => null,
])

@php
    $tag = $href ? 'a' : 'div';
@endphp

<{{ $tag }}
    @if ($href) href="{{ $href }}" wire:navigate @endif
    {{ $attributes->class([
        '@container block min-w-0 rounded-2xl border bg-white transition',
        'p-4 sm:p-5' => $size === 'lg',
        'p-4' => $size === 'sm',
        'border-zinc-200' => $tone === 'default',
        'border-amber-300 ring-1 ring-amber-200' => $tone === 'attention',
        'hover:border-brand-200 hover:shadow-md hover:shadow-brand-900/5' => $href,
    ]) }}
>
    <p class="text-sm font-medium text-zinc-500">{{ $label }}</p>
    {{-- The number shrinks with the card, so ₱24,265.00 fits a half-width card on a phone. --}}
    <p @class([
        'font-bold tracking-tight text-zinc-900 tabular-nums [overflow-wrap:anywhere]',
        'mt-2 text-lg @min-[8rem]:text-xl @min-[10rem]:text-2xl @min-[13rem]:text-3xl' => $size === 'lg',
        'mt-1 text-base @min-[8rem]:text-lg' => $size === 'sm',
    ])>{{ $value }}</p>
    @if ($hint)
        <p class="mt-1 text-xs text-zinc-500">{{ $hint }}</p>
    @endif
    @if ($cta)
        <p @class([
            'mt-3 text-sm font-semibold',
            'text-amber-700' => $tone === 'attention',
            'text-brand-600' => $tone !== 'attention',
        ])>{{ $cta }} <span aria-hidden="true">&rarr;</span></p>
    @endif
</{{ $tag }}>
