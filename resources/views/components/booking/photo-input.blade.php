@props([
    'model',
    'id',
    'files' => [],
    'discard',
    'title' => null,
    'hint' => null,
])

{{--
    Photos of the vehicle's condition for a handover form: the back camera opens on
    phones, several photos can be added, and each can be removed before saving.
    The surrounding form tracks livewire-upload-* events for this input's id and
    disables its submit button while photos are still uploading.
--}}
<flux:field {{ $attributes }}>
    <flux:label>{{ $title ?? __('Photos of the car\'s condition') }}</flux:label>

    <input id="{{ $id }}" type="file" wire:model="{{ $model }}" accept="image/*" capture="environment" multiple class="peer sr-only" />

    <x-upload.picker
        :for="$id"
        icon="camera"
        :title="$files ? __('Add more photos') : __('Take photos of the car')"
        :hint="$hint ?? __('All four sides, the dashboard (odometer and fuel), and close-ups of any scratches, dents, or other faults. Up to :count photos.', ['count' => \App\Models\HandoverPhoto::MAX_PER_STAGE])"
        x-show="! photosUploading"
    />

    <div x-show="photosUploading" x-cloak role="status" class="flex min-w-0 items-center gap-3 rounded-xl border border-zinc-200 p-4 text-sm font-medium text-zinc-800">
        <flux:icon.loading class="size-5 shrink-0 text-brand-600" />
        <span>{{ __('Uploading photos…') }} <span x-text="photosProgress + '%'"></span></span>
    </div>

    @if ($files)
        <div x-show="! photosUploading" class="mt-3 grid min-w-0 grid-cols-3 gap-2 sm:grid-cols-4" data-test="{{ $id }}-previews">
            @foreach ($files as $index => $file)
                <div wire:key="{{ $id }}-{{ $index }}-{{ $file->getFilename() }}" class="relative">
                    @if ($file->isPreviewable())
                        <img src="{{ $file->temporaryUrl() }}" alt="" class="aspect-4/3 w-full rounded-lg object-cover" />
                    @else
                        <span class="flex aspect-4/3 w-full items-center justify-center rounded-lg bg-zinc-100 text-zinc-400">
                            <flux:icon.photo />
                        </span>
                    @endif
                    <div class="absolute end-1 top-1">
                        <flux:button size="xs" icon="x-mark" wire:click="{{ $discard }}({{ $index }})" :aria-label="__('Remove photo')" />
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <flux:error :name="$model" />
    <flux:error :name="$model.'.*'" />
</flux:field>
