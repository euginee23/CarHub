{{-- A renter's approved government IDs, for the rental company and administrators to check against the person at handover. --}}
@props(['renter'])

@php
    $documents = $renter->identityDocuments()
        ->whereIn('type', \App\Enums\DocumentType::governmentIds())
        ->where('status', \App\Enums\DocumentStatus::Approved)
        ->orderBy('type')
        ->get();
@endphp

<div {{ $attributes->class('space-y-2') }} data-test="renter-ids">
    @forelse ($documents as $document)
        <a
            href="{{ route('documents.show', $document) }}"
            target="_blank"
            wire:key="renter-id-{{ $document->id }}"
            class="flex min-w-0 items-center gap-3 rounded-lg border border-zinc-200 p-2 transition hover:border-brand-300 hover:bg-brand-50"
        >
            @if (str_ends_with(strtolower($document->path), '.pdf'))
                <span class="flex size-12 shrink-0 items-center justify-center rounded-md bg-zinc-100 text-xs font-semibold text-zinc-500">PDF</span>
            @else
                <img src="{{ route('documents.show', $document) }}" alt="{{ $document->type->label() }}" class="size-12 shrink-0 rounded-md object-cover" loading="lazy" />
            @endif
            <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-zinc-900">{{ $document->type->label() }}</span>
                <span class="block text-xs text-zinc-500">{{ __('Approved :date', ['date' => $document->reviewed_at?->format('M j, Y')]) }}</span>
            </span>
        </a>
    @empty
        <p class="text-sm text-zinc-500">{{ __('No approved IDs yet.') }}</p>
    @endforelse
</div>
