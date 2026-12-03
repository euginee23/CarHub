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
use Illuminate\Support\Number;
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
     * Send the attached ID for review. Not named upload(): in the browser,
     * wire:submit="upload" resolves to Livewire's own $wire.upload() file
     * uploader, which throws and leaves the button spinning.
     */
    public function submitForReview(SubmitIdentityDocument $submitIdentityDocument): void
    {
        $this->validate([
            'type' => ['required', Rule::in(array_map(fn (DocumentType $type) => $type->value, $this->availableTypes))],
            'file' => $this->fileRules(),
        ], attributes: $this->validationAttributes());

        $document = $submitIdentityDocument->handle(Auth::user(), DocumentType::from($this->type), $this->file);

        $this->reset(['type', 'file']);
        $this->justUploaded = $document->type;
        $this->refreshDocuments();
    }

    /**
     * Check a photo as soon as it arrives. This also clears an earlier error about
     * it (e.g. "required" from pressing Upload ID too soon), which would otherwise
     * stay in the error bag and hide the attached photo.
     */
    public function updatedFile(): void
    {
        $this->validateOnly('file', ['file' => $this->fileRules()], attributes: $this->validationAttributes());
    }

    /**
     * @return array<int, string>
     */
    protected function fileRules(): array
    {
        return ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.VerificationDocument::MAX_UPLOAD_KILOBYTES];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return ['type' => __('ID type'), 'file' => __('ID photo')];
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

        @php($photoInputId = 'id-photo-'.$onFile)

        {{-- Keyed by the number on file so the form, and its file input, start empty for the next ID. --}}
        <form
            wire:submit="submitForReview"
            wire:key="id-upload-form-{{ $onFile }}"
            class="space-y-5"
            x-data="{
                uploading: false,
                progress: 0,
                problem: '',
                fileName: '',
                maxBytes: {{ VerificationDocument::MAX_UPLOAD_KILOBYTES * 1024 }},
                {{-- Runs before Livewire sees the file, so an oversized or unsupported one is never sent. --}}
                checkFile(event) {
                    if (event.target.type !== 'file') return;
                    this.problem = '';
                    const file = event.target.files?.[0];
                    if (! file) return;
                    const supported = /\.(jpe?g|png|pdf)$/i.test(file.name) || ['image/jpeg', 'image/png', 'application/pdf'].includes(file.type);
                    if (supported && file.size <= this.maxBytes) {
                        this.fileName = file.name;
                        return;
                    }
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

            <flux:select wire:model="type" :label="__('ID type')" :placeholder="__('Choose an ID…')">
                @foreach ($this->availableTypes as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:field>
                <flux:label>{{ __('Photo or scan') }}</flux:label>

                <input id="{{ $photoInputId }}" type="file" wire:model="file" accept="image/*,application/pdf" class="peer sr-only" data-test="id-photo-input" />

                {{-- min-w-0 on each card: Flux's field is a grid, so without it a long filename widens the whole page. --}}
                <div x-show="uploading" x-cloak role="status" class="min-w-0 rounded-xl border border-zinc-200 p-4 dark:border-white/10">
                    <div class="flex items-center gap-3">
                        <flux:icon.loading class="size-5 shrink-0 text-brand-600" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-zinc-800 dark:text-white" x-text="fileName"></p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Uploading…') }} <span x-text="progress + '%'"></span></p>
                        </div>
                    </div>
                    <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10">
                        <div class="h-full rounded-full bg-brand-600 transition-[width] duration-300 ease-out" x-bind:style="{ width: progress + '%' }"></div>
                    </div>
                </div>

                @if ($file && ! $errors->has('file'))
                    <div x-show="! uploading" class="flex min-w-0 items-center gap-3 rounded-xl border border-green-600/30 bg-green-50 p-3 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/30 dark:border-green-500/30 dark:bg-green-500/10" data-test="id-photo-ready">
                        @if ($file->isPreviewable())
                            <img src="{{ $file->temporaryUrl() }}" alt="{{ __('Preview of your ID') }}" class="size-14 shrink-0 rounded-lg bg-white object-cover" />
                        @else
                            <span class="flex size-14 shrink-0 items-center justify-center rounded-lg bg-white text-zinc-500 dark:bg-white/10">
                                <flux:icon.document-text />
                            </span>
                        @endif
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-zinc-800 dark:text-white">{{ $file->getClientOriginalName() }}</p>
                            <p class="flex items-center gap-1 text-xs text-green-700 dark:text-green-400">
                                <flux:icon.check-circle variant="micro" class="shrink-0" />
                                {{ __('Ready to send · :size', ['size' => Number::fileSize($file->getSize(), precision: 1)]) }}
                            </p>
                        </div>
                        <label for="{{ $photoInputId }}" class="shrink-0 cursor-pointer rounded-md px-2.5 py-1.5 text-sm font-medium text-brand-600 hover:bg-white active:bg-white dark:text-brand-400 dark:hover:bg-white/10">
                            {{ __('Change') }}
                        </label>
                    </div>
                @else
                    <x-upload.picker
                        :for="$photoInputId"
                        :title="__('Take a photo or choose a file')"
                        :hint="__('JPG, PNG, or PDF up to 5 MB. Make sure your name and photo are readable.')"
                        x-show="! uploading"
                        data-test="id-photo-picker"
                    />
                @endif

                <div x-show="problem" x-cloak role="alert" class="mt-3 flex items-start gap-2 text-sm font-medium text-red-500 dark:text-red-400">
                    <flux:icon.exclamation-triangle variant="mini" class="shrink-0" />
                    <span x-text="problem"></span>
                </div>

                <div x-show="! uploading">
                    <flux:error name="file" />
                </div>
            </flux:field>

            {{-- Hidden while the photo uploads, so there is nothing to press until it has arrived. --}}
            <div x-show="! uploading" class="space-y-2">
                <flux:button type="submit" variant="primary" class="w-full sm:w-auto" data-test="upload-id">{{ __('Upload ID') }}</flux:button>
                @if ($onFile === 0)
                    <flux:text class="text-xs">{{ __('You add your second ID here right after this one is sent.') }}</flux:text>
                @endif
            </div>
        </form>
    @endif
</div>
