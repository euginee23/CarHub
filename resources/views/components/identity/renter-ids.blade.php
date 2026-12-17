{{-- A renter's approved government IDs, front and back, for the rental company and administrators to check against the person at handover. --}}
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
        @php
            $photos = array_filter([
                ['label' => $document->type->frontLabel(), 'url' => route('documents.show', $document), 'pdf' => $document->isPdf()],
                $document->hasBack() ? ['label' => __('Back'), 'url' => route('documents.back', $document), 'pdf' => $document->isPdf(back: true)] : null,
            ]);
        @endphp
        <div wire:key="renter-id-{{ $document->id }}" class="flex min-w-0 items-center gap-3 rounded-lg border border-zinc-200 p-2">
            <div class="flex shrink-0 gap-1.5">
                @foreach ($photos as $photo)
                    <a href="{{ $photo['url'] }}" target="_blank" class="block rounded-md transition hover:ring-2 hover:ring-brand-300" title="{{ $document->type->label() }} — {{ $photo['label'] }}">
                        @if ($photo['pdf'])
                            <span class="flex size-12 items-center justify-center rounded-md bg-zinc-100 text-xs font-semibold text-zinc-500">PDF</span>
                        @else
                            <img src="{{ $photo['url'] }}" alt="{{ $document->type->label() }} — {{ $photo['label'] }}" class="size-12 rounded-md object-cover" loading="lazy" />
                        @endif
                    </a>
                @endforeach
            </div>
            <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-zinc-900">{{ $document->type->label() }}</span>
                <span class="block text-xs text-zinc-500">
                    {{ __('Approved :date', ['date' => $document->reviewed_at?->format('M j, Y')]) }}
                    @if ($document->hasBack())
                        &middot; {{ __('Front and back') }}
                    @endif
                </span>
            </span>
        </div>
    @empty
        <p class="text-sm text-zinc-500">{{ __('No approved IDs yet.') }}</p>
    @endforelse
</div>
