{{-- Thumbnails of one stage's condition photos; each opens full size in a new tab. --}}
@props(['booking', 'photos'])

@if ($photos->isNotEmpty())
    <div {{ $attributes->class('mt-3 grid grid-cols-4 gap-2') }} data-test="handover-photos">
        @foreach ($photos as $photo)
            <a
                href="{{ route('bookings.handover-photos.show', [$booking, $photo]) }}"
                target="_blank"
                wire:key="handover-photo-{{ $photo->id }}"
                class="block overflow-hidden rounded-lg bg-zinc-200 ring-brand-500 hover:ring-2"
            >
                <img src="{{ route('bookings.handover-photos.show', [$booking, $photo]) }}" alt="{{ __('Condition photo :number', ['number' => $loop->iteration]) }}" class="aspect-square w-full object-cover" loading="lazy" />
            </a>
        @endforeach
    </div>
@endif
