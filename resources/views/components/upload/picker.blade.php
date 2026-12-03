@props([
    'for',
    'title',
    'hint' => null,
    'icon' => 'camera',
])

{{--
    A large tap target for a visually hidden file input. Place it right after an
    <input class="peer sr-only"> with the matching id so the keyboard focus ring
    shows here. On a phone, tapping it offers the camera as well as files.
--}}
<label
    for="{{ $for }}"
    {{ $attributes->class([
        'flex min-w-0 cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed border-zinc-300 px-4 py-6 text-center transition-colors',
        'hover:border-brand-500 hover:bg-brand-50/60 active:bg-brand-50',
        'peer-focus-visible:border-brand-500 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/30',
        'dark:border-white/20 dark:hover:bg-white/5',
    ]) }}
>
    <span class="flex size-11 items-center justify-center rounded-full bg-brand-50 text-brand-600 dark:bg-brand-500/15 dark:text-brand-400">
        <flux:icon :name="$icon" />
    </span>
    <span class="text-sm font-medium text-zinc-800 dark:text-white">{{ $title }}</span>
    @if ($hint)
        <span class="max-w-sm text-xs text-zinc-500 dark:text-zinc-400">{{ $hint }}</span>
    @endif
</label>
