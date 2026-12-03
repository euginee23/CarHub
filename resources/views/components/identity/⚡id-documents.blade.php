<?php

use App\Actions\Identity\SubmitIdentityDocument;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IdentityStatus;
use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads {
        _uploadErrored as protected reportFailedUpload;
    }

    public string $type = '';

    public ?TemporaryUploadedFile $file = null;

    /**
     * The kind of ID the renter just sent, so the page can confirm it arrived.
     */
    public ?DocumentType $justUploaded = null;

    /**
     * The renter's IDs on file, newest first.
     *
     * @return Collection<int, VerificationDocument>
     */
    #[Computed]
    public function documents(): Collection
    {
        return Auth::user()->identityDocuments()->latest()->get();
    }

    /**
     * The IDs that count towards the two-ID requirement.
     *
     * @return Collection<int, VerificationDocument>
     */
    #[Computed]
    public function activeDocuments(): Collection
    {
        return $this->documents->filter(fn (VerificationDocument $document) => $document->status !== DocumentStatus::Rejected)->values();
    }

    /**
     * ID types the renter can still add: government IDs they do not already have on file.
     *
     * @return array<int, DocumentType>
     */
    #[Computed]
    public function availableTypes(): array
    {
        $taken = $this->activeDocuments->map(fn (VerificationDocument $document) => $document->type)->all();

        return array_values(array_filter(DocumentType::governmentIds(), fn (DocumentType $type) => ! in_array($type, $taken, true)));
    }

    /**
     * Upload one ID for review.
     */
    public function upload(SubmitIdentityDocument $submitIdentityDocument): void
    {
        $this->validate([
            'type' => ['required', Rule::in(array_map(fn (DocumentType $type) => $type->value, $this->availableTypes))],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.VerificationDocument::MAX_UPLOAD_KILOBYTES],
        ], attributes: ['type' => __('ID type'), 'file' => __('ID photo')]);

        $document = $submitIdentityDocument->handle(Auth::user(), DocumentType::from($this->type), $this->file);

        $this->reset(['type', 'file']);
        $this->justUploaded = $document->type;
        $this->refreshDocuments();
    }

    /**
     * Replace Livewire's bare "The file failed to upload." with advice the renter
     * can act on. It is called when the photo never reached the server (a dropped
     * connection or a rejected request); errors from the upload's own validation
     * arrive as JSON and are kept as they are.
     *
     * @throws ValidationException
     */
    public function _uploadErrored(string $name, ?string $errorsInJson, bool $isMultiple): void
    {
        try {
            $this->reportFailedUpload($name, $errorsInJson, $isMultiple);
        } catch (ValidationException $exception) {
            if ($errorsInJson !== null) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                $name => __('Your photo did not finish uploading. Check your internet connection and choose the file again.'),
            ]);
        }
    }

    /**
     * Withdraw an ID that has not been reviewed yet.
     */
    public function remove(int $documentId): void
    {
        $document = Auth::user()->identityDocuments()->where('status', DocumentStatus::Pending)->findOrFail($documentId);

        Storage::disk(VerificationDocument::DISK)->delete($document->path);
        $document->delete();

        $this->justUploaded = null;
        $this->refreshDocuments();
    }

    /**
     * Forget cached document lists and let the page know the renter's IDs changed.
     */
    protected function refreshDocuments(): void
    {
        unset($this->documents, $this->activeDocuments, $this->availableTypes);

        $this->dispatch('identity-documents-updated');
    }
}; ?>

<div class="space-y-6">
    @php($approvedCount = $this->documents->where('status', DocumentStatus::Approved)->count())

    @switch(auth()->user()->identityStatus())
        @case(IdentityStatus::Approved)
            <flux:callout variant="success" icon="check-badge" :heading="__('Your identity is verified')">
                <flux:callout.text>{{ __('Two government IDs have been approved. You can now book vehicles.') }}</flux:callout.text>
            </flux:callout>
            @break
        @case(IdentityStatus::Pending)
            <flux:callout variant="warning" icon="clock" :heading="__('Waiting for an administrator to review your IDs')">
                <flux:callout.text>{{ __('Both IDs are uploaded. You can use CarHub as soon as an administrator approves them — we will notify you.') }}</flux:callout.text>
                <flux:callout.text>{{ __(':approved of :required approved.', ['approved' => $approvedCount, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}</flux:callout.text>
            </flux:callout>
            @break
        @default
            <flux:callout icon="identification" :heading="__('Upload two valid government IDs to start renting')">
                <flux:callout.text>
                    {{ __('Upload two different IDs — for example your driver\'s license plus a passport, UMID, or PhilSys ID. An administrator checks each one before you can book; rental companies only see that you are verified.') }}
                </flux:callout.text>
            </flux:callout>
    @endswitch

    @if ($this->documents->isNotEmpty())
        <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
            @foreach ($this->documents as $document)
                <li wire:key="id-document-{{ $document->id }}" class="flex flex-wrap items-center justify-between gap-3 p-3 text-sm">
                    <div class="min-w-0">
                        <flux:link :href="route('documents.show', $document)" target="_blank" class="font-medium">{{ $document->type->label() }}</flux:link>
                        <p class="text-xs text-zinc-500">
                            {{ __('Uploaded :date', ['date' => $document->created_at->format('M j, Y')]) }}
                            @if ($document->rejection_reason)
                                &middot; <span class="text-red-600">{{ $document->rejection_reason }}</span>
                            @endif
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:badge size="sm" :color="$document->status->color()">{{ $document->status->label() }}</flux:badge>
                        @if ($document->status === DocumentStatus::Pending)
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="remove({{ $document->id }})" wire:confirm="{{ __('Withdraw this ID?') }}" :aria-label="__('Withdraw')" />
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @php($onFile = $this->activeDocuments->count())

    @if ($onFile < User::REQUIRED_IDENTITY_DOCUMENTS)
        @if ($justUploaded)
            <flux:callout variant="success" icon="check-circle" :heading="__(':type uploaded', ['type' => $justUploaded->label()])" data-test="id-uploaded">
                <flux:callout.text>{{ __('Now upload a second, different ID below.') }}</flux:callout.text>
            </flux:callout>
        @endif

        {{-- Keyed by the number on file so the form (and Flux's wire:ignore'd file picker) starts empty for the next ID. --}}
        <form
            wire:submit="upload"
            wire:key="id-upload-form-{{ $onFile }}"
            class="space-y-4"
            x-data="{
                uploading: false,
                progress: 0,
                problem: '',
                maxBytes: {{ VerificationDocument::MAX_UPLOAD_KILOBYTES * 1024 }},
                {{-- Runs before Livewire sees the file, so an oversized or unsupported one is never sent. --}}
                checkFile(event) {
                    if (event.target.type !== 'file') return;
                    this.problem = '';
                    const file = event.target.files?.[0];
                    if (! file) return;
                    const supported = /\.(jpe?g|png|pdf)$/i.test(file.name) || ['image/jpeg', 'image/png', 'application/pdf'].includes(file.type);
                    if (supported && file.size <= this.maxBytes) return;
                    event.stopPropagation();
                    event.target.value = '';
                    this.problem = supported
                        ? @js(__('That file is :size MB, over the 5 MB limit. Take a new photo of the ID, or a screenshot of it, and choose that instead.')).replace(':size', (file.size / 1048576).toFixed(1))
                        : @js(__('Choose a JPG, PNG, or PDF file.'));
                },
            }"
            x-on:change.capture="checkFile($event)"
            x-on:livewire-upload-start="uploading = true; progress = 0; problem = ''"
            x-on:livewire-upload-progress="progress = $event.detail.progress"
            x-on:livewire-upload-finish="uploading = false"
            x-on:livewire-upload-error="uploading = false"
            x-on:livewire-upload-cancel="uploading = false"
        >
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <flux:heading size="sm">{{ __('ID :number of :required', ['number' => $onFile + 1, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}</flux:heading>
                    <flux:text class="text-xs">{{ __(':count of :required uploaded', ['count' => $onFile, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}</flux:text>
                </div>
                <div class="flex gap-1.5" aria-hidden="true">
                    @foreach (range(1, User::REQUIRED_IDENTITY_DOCUMENTS) as $step)
                        <span @class([
                            'h-1.5 flex-1 rounded-full',
                            'bg-green-600' => $step <= $onFile,
                            'bg-brand-600' => $step === $onFile + 1,
                            'bg-zinc-200 dark:bg-white/10' => $step > $onFile + 1,
                        ])></span>
                    @endforeach
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="type" :label="__('ID type')" :placeholder="__('Choose an ID…')">
                    @foreach ($this->availableTypes as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="file" wire:model="file" :label="__('Photo or scan')" accept="image/*,application/pdf" />
            </div>

            <div x-show="uploading" x-cloak class="space-y-1.5" role="status">
                <div class="flex justify-between text-xs text-zinc-500">
                    <span>{{ __('Uploading photo…') }}</span>
                    <span x-text="progress + '%'"></span>
                </div>
                <div class="h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10">
                    <div class="h-full rounded-full bg-brand-600 transition-[width] duration-300 ease-out" x-bind:style="{ width: progress + '%' }"></div>
                </div>
            </div>

            <div x-show="problem" x-cloak role="alert" class="flex items-start gap-2 text-sm font-medium text-red-500 dark:text-red-400">
                <flux:icon.exclamation-triangle variant="mini" class="shrink-0" />
                <span x-text="problem"></span>
            </div>

            @if ($file && ! $errors->has('file'))
                <div x-show="! uploading" class="flex items-start gap-2 text-sm text-zinc-600 dark:text-zinc-300" data-test="id-photo-ready">
                    <flux:icon.check-circle variant="mini" class="shrink-0 text-green-600" />
                    <span>{{ __(':name is attached. Press “Upload ID” to send it for review.', ['name' => $file->getClientOriginalName()]) }}</span>
                </div>
            @endif

            <flux:text class="text-xs">{{ __('JPG, PNG, or PDF up to 5 MB. Make sure your name and photo are readable.') }}</flux:text>
            <flux:button type="submit" variant="primary" size="sm" data-test="upload-id" x-bind:disabled="uploading">{{ __('Upload ID') }}</flux:button>
        </form>
    @endif
</div>
