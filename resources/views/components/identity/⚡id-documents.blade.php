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

    /**
     * The front of the ID, the passport's photo page, or the selfie.
     */
    public ?TemporaryUploadedFile $file = null;

    /**
     * The back of a card ID; passports and the selfie have none.
     */
    public ?TemporaryUploadedFile $backFile = null;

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
     * The IDs and selfie on file: awaiting review or approved.
     *
     * @return Collection<int, VerificationDocument>
     */
    #[Computed]
    public function activeDocuments(): Collection
    {
        return $this->documents->filter(fn (VerificationDocument $document) => $document->status !== DocumentStatus::Rejected)->values();
    }

    /**
     * The government IDs that count towards the two-ID requirement.
     *
     * @return Collection<int, VerificationDocument>
     */
    #[Computed]
    public function activeIds(): Collection
    {
        return $this->activeDocuments->filter(fn (VerificationDocument $document) => $document->type !== DocumentType::Selfie)->values();
    }

    /**
     * Whether the last step is due: both IDs are on file, but no selfie holding one.
     */
    #[Computed]
    public function needsSelfie(): bool
    {
        return $this->activeIds->count() >= User::REQUIRED_IDENTITY_DOCUMENTS
            && ! $this->activeDocuments->contains(fn (VerificationDocument $document) => $document->type === DocumentType::Selfie)
            && ! Auth::user()->hasVerifiedIdentity();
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
     * The ID being uploaded: the selfie at the last step, otherwise the type the renter chose.
     */
    #[Computed]
    public function selectedType(): ?DocumentType
    {
        return $this->needsSelfie ? DocumentType::Selfie : DocumentType::tryFrom($this->type);
    }

    /**
     * Whether this step asks for the back of the ID too. Until a type is chosen it
     * does, since every ID but a passport has a back.
     */
    #[Computed]
    public function needsBack(): bool
    {
        return ! $this->needsSelfie && ($this->selectedType?->needsBackPhoto() ?? true);
    }

    /**
     * The photos this step asks for, in order.
     *
     * @return array<int, array{key: string, property: string, label: string, test: string, guide: string, camera: string, cameraHint: string, preview: string}>
     */
    #[Computed]
    public function sides(): array
    {
        if ($this->needsSelfie) {
            return [[
                'key' => 'selfie', 'property' => 'file', 'label' => __('Your selfie'), 'test' => 'id-photo', 'guide' => 'face',
                'camera' => __('Take a selfie with your ID'), 'cameraHint' => __('Uses your front camera. Hold the ID next to your face.'),
                'preview' => __('Preview of your selfie'),
            ]];
        }

        if ($this->selectedType === DocumentType::Passport) {
            return [[
                'key' => 'front', 'property' => 'file', 'label' => __('Photo page of the passport'), 'test' => 'id-photo', 'guide' => 'card',
                'camera' => __('Scan the photo page'), 'cameraHint' => __('Open the passport at the page with your photo and line it up in the frame.'),
                'preview' => __('Preview of your ID'),
            ]];
        }

        return [
            [
                'key' => 'front', 'property' => 'file', 'label' => __('Front of the ID'), 'test' => 'id-photo', 'guide' => 'card',
                'camera' => __('Scan the front'), 'cameraHint' => __('Uses your back camera. Line the front of the ID up in the frame.'),
                'preview' => __('Preview of your ID'),
            ],
            [
                'key' => 'back', 'property' => 'backFile', 'label' => __('Back of the ID'), 'test' => 'id-back', 'guide' => 'card',
                'camera' => __('Scan the back'), 'cameraHint' => __('Turn the ID over and line the back up in the frame.'),
                'preview' => __('Preview of the back of your ID'),
            ],
        ];
    }

    /**
     * Send the attached ID for review. Not named upload(): in the browser,
     * wire:submit="upload" resolves to Livewire's own $wire.upload() file
     * uploader, which throws and leaves the button spinning.
     */
    public function submitForReview(SubmitIdentityDocument $submitIdentityDocument): void
    {
        if ($this->needsSelfie) {
            $this->type = DocumentType::Selfie->value;
        }

        $this->validate([
            'type' => ['required', Rule::in($this->needsSelfie
                ? [DocumentType::Selfie->value]
                : array_map(fn (DocumentType $type) => $type->value, $this->availableTypes))],
            'file' => $this->fileRules(),
            'backFile' => $this->backFileRules(),
        ], attributes: $this->validationAttributes());

        $document = $submitIdentityDocument->handle(Auth::user(), DocumentType::from($this->type), $this->file, $this->needsBack ? $this->backFile : null);

        $this->reset(['type', 'file', 'backFile']);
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
     * Check the back of the ID as soon as it arrives, clearing an earlier error for it.
     */
    public function updatedBackFile(): void
    {
        $this->validateOnly('backFile', ['backFile' => $this->backFileRules()], attributes: $this->validationAttributes());
    }

    /**
     * A passport has no back: drop one attached for another kind of ID.
     */
    public function updatedType(): void
    {
        unset($this->selectedType, $this->needsBack, $this->sides);

        if (! $this->needsBack) {
            $this->reset('backFile');
            $this->resetErrorBag('backFile');
        }
    }

    /**
     * @return array<int, string>
     */
    protected function fileRules(): array
    {
        return ['required', 'file', $this->needsSelfie ? 'mimes:jpg,jpeg,png' : 'mimes:jpg,jpeg,png,pdf', 'max:'.VerificationDocument::MAX_UPLOAD_KILOBYTES];
    }

    /**
     * @return array<int, string>
     */
    protected function backFileRules(): array
    {
        return [$this->needsBack ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.VerificationDocument::MAX_UPLOAD_KILOBYTES];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'type' => __('ID type'),
            'file' => match (true) {
                $this->needsSelfie => __('selfie'),
                $this->selectedType === DocumentType::Passport => __('photo page'),
                default => __('front of the ID'),
            },
            'backFile' => __('back of the ID'),
        ];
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

        Storage::disk(VerificationDocument::DISK)->delete(array_filter([$document->path, $document->back_path]));
        $document->delete();

        $this->justUploaded = null;
        $this->refreshDocuments();
    }

    /**
     * Forget cached document lists and let the page know the renter's IDs changed.
     */
    protected function refreshDocuments(): void
    {
        unset($this->documents, $this->activeDocuments, $this->activeIds, $this->needsSelfie, $this->availableTypes, $this->selectedType, $this->needsBack, $this->sides);

        $this->dispatch('identity-documents-updated');
    }
}; ?>

<div class="space-y-6">
    @php($approvedCount = $this->activeIds->where('status', DocumentStatus::Approved)->count())

    @switch(auth()->user()->identityStatus())
        @case(IdentityStatus::Approved)
            <flux:callout variant="success" icon="check-badge" :heading="__('Your identity is verified')">
                <flux:callout.text>{{ __('Two government IDs have been approved. You can now book vehicles.') }}</flux:callout.text>
            </flux:callout>
            @break
        @case(IdentityStatus::Pending)
            <flux:callout variant="warning" icon="clock" :heading="__('Waiting for an administrator to review your IDs')">
                <flux:callout.text>{{ __('Your two IDs and your selfie are uploaded. An administrator approves them together, and you can use CarHub as soon as they do — we will notify you.') }}</flux:callout.text>
                <flux:callout.text>{{ __(':approved of :required approved.', ['approved' => $approvedCount, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}</flux:callout.text>
            </flux:callout>
            @break
        @default
            <flux:callout icon="identification" :heading="__('Scan two valid government IDs and take a selfie to start renting')">
                <flux:callout.text>
                    {{ __('Scan two different IDs with your camera — for example your driver\'s license plus a passport, UMID, or PhilSys ID — then take a selfie holding one of them. An administrator checks them before you can book. The rental companies you book with can also see your approved IDs.') }}
                </flux:callout.text>
            </flux:callout>
    @endswitch

    @if ($this->documents->isNotEmpty())
        <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
            @foreach ($this->documents as $document)
                <li wire:key="id-document-{{ $document->id }}" class="flex flex-wrap items-center justify-between gap-3 p-3 text-sm">
                    <div class="min-w-0">
                        <flux:link :href="route('documents.show', $document)" target="_blank" class="font-medium">{{ $document->type->label() }}</flux:link>
                        @if ($document->hasBack())
                            <span class="text-zinc-400">&middot;</span>
                            <flux:link :href="route('documents.back', $document)" target="_blank" class="text-xs" data-test="id-back-link">{{ __('Back') }}</flux:link>
                        @endif
                        <p class="text-xs text-zinc-500">
                            {{ __('Uploaded :date', ['date' => $document->created_at->format('M j, Y')]) }}
                            @if ($document->rejection_reason)
                                &middot; <span class="text-red-600">{{ $document->rejection_reason }}</span>
                            @endif
                        </p>
                        @if ($document->status === DocumentStatus::Rejected)
                            <p class="text-xs font-medium text-red-600">
                                {{ $document->type === DocumentType::Selfie ? __('Please take a new selfie below.') : __('Please upload another valid ID below.') }}
                            </p>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:badge size="sm" :color="$document->status->color()">{{ $document->status->label() }}</flux:badge>
                        @if ($document->status === DocumentStatus::Pending)
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="remove({{ $document->id }})" wire:confirm="{{ __('Withdraw this upload?') }}" :aria-label="__('Withdraw')" />
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @php($onFile = $this->activeIds->count())
    @php($selfieStep = $this->needsSelfie)

    @if ($onFile < User::REQUIRED_IDENTITY_DOCUMENTS || $selfieStep)
        @if ($justUploaded)
            <flux:callout variant="success" icon="check-circle" :heading="__(':type uploaded', ['type' => $justUploaded->label()])" data-test="id-uploaded">
                <flux:callout.text>{{ $selfieStep ? __('Last step: take a selfie holding one of your IDs.') : __('Now scan a second, different ID below.') }}</flux:callout.text>
            </flux:callout>
        @endif

        @php($stepKey = $selfieStep ? 'selfie' : $onFile)
        @php($photoInputId = 'id-photo-'.$stepKey)

        {{-- Keyed by the step so the form, and its file inputs, start empty for the next ID or the selfie. --}}
        <form
            wire:submit="submitForReview"
            wire:key="id-upload-form-{{ $stepKey }}"
            class="space-y-5"
            x-data="{ busy: 0 }"
            x-on:livewire-upload-start="busy++"
            x-on:livewire-upload-finish="busy = Math.max(0, busy - 1)"
            x-on:livewire-upload-error="busy = Math.max(0, busy - 1)"
            x-on:livewire-upload-cancel="busy = Math.max(0, busy - 1)"
        >
            @php($totalSteps = User::REQUIRED_IDENTITY_DOCUMENTS + 1)
            @php($currentStep = $selfieStep ? $totalSteps : $onFile + 1)

            <div class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <flux:heading size="sm">
                        {{ $selfieStep ? __('Selfie with your ID') : __('ID :number of :required', ['number' => $onFile + 1, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}
                    </flux:heading>
                    <flux:text class="text-xs">{{ __('Step :step of :total', ['step' => $currentStep, 'total' => $totalSteps]) }} &middot; {{ __(':count of :required uploaded', ['count' => $onFile, 'required' => User::REQUIRED_IDENTITY_DOCUMENTS]) }}</flux:text>
                </div>
                <div class="flex gap-1.5" aria-hidden="true">
                    @foreach (range(1, $totalSteps) as $step)
                        <span @class([
                            'h-1.5 flex-1 rounded-full',
                            'bg-green-600' => $step < $currentStep,
                            'bg-brand-600' => $step === $currentStep,
                            'bg-zinc-200 dark:bg-white/10' => $step > $currentStep,
                        ])></span>
                    @endforeach
                </div>
            </div>

            @if ($selfieStep)
                <flux:text>{{ __('Take a photo of your face holding one of the IDs you uploaded, so we can see the ID belongs to you — like the face check in e-wallets. Use good light and keep your face and the ID\'s photo uncovered.') }}</flux:text>
            @else
                <flux:select wire:model.live="type" :label="__('ID type')" :placeholder="__('Choose an ID…')" data-test="id-type">
                    @foreach ($this->availableTypes as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:text class="text-sm" data-test="id-sides-tip">
                    {{ $this->needsBack
                        ? __('Take one photo of the front and one of the back. Keep all four corners in the photo, with no glare, so your name, photo and details are easy to read.')
                        : __('Take one photo of the page with your photo. Keep the whole page in the photo, with no glare, so your name, photo and details are easy to read.') }}
                </flux:text>
            @endif

            @php($sides = $this->sides)

            <div @class(['grid gap-5', 'sm:grid-cols-2' => count($sides) > 1])>
                @foreach ($sides as $side)
                    @php($property = $side['property'])
                    @php($picked = $this->{$property})
                    @php($inputId = $photoInputId.'-'.$side['key'])

                    {{-- Each photo tracks its own upload; min-w-0 because this is a grid cell and Flux's field is a grid too. --}}
                    <div
                        wire:key="id-side-{{ $stepKey }}-{{ $side['key'] }}"
                        class="min-w-0"
                        data-test="{{ $side['test'] }}-side"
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
                        <flux:field>
                            <flux:label>{{ $side['label'] }}</flux:label>

                            <input
                                id="{{ $inputId }}"
                                type="file"
                                wire:model="{{ $property }}"
                                accept="{{ $selfieStep ? 'image/jpeg,image/png' : 'image/*,application/pdf' }}"
                                @if ($selfieStep) capture="user" @endif
                                class="peer sr-only"
                                data-test="{{ $side['test'] }}-input"
                            />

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

                            @if ($picked && ! $errors->has($property))
                                <div x-show="! uploading" class="min-w-0 space-y-2 rounded-xl border border-green-600/30 bg-green-50 p-3 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500/30 dark:border-green-500/30 dark:bg-green-500/10" data-test="{{ $side['test'] }}-ready">
                                    @if ($picked->isPreviewable())
                                        <img src="{{ $picked->temporaryUrl() }}" alt="{{ $side['preview'] }}" class="h-36 w-full rounded-lg bg-white object-contain" />
                                    @else
                                        <span class="flex h-36 w-full items-center justify-center rounded-lg bg-white text-zinc-500 dark:bg-white/10">
                                            <flux:icon.document-text />
                                        </span>
                                    @endif
                                    <div class="flex min-w-0 items-center gap-2">
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm font-medium text-zinc-800 dark:text-white">{{ $picked->getClientOriginalName() }}</p>
                                            <p class="flex items-center gap-1 text-xs text-green-700 dark:text-green-400">
                                                <flux:icon.check-circle variant="micro" class="shrink-0" />
                                                {{ __('Ready to send · :size', ['size' => Number::fileSize($picked->getSize(), precision: 1)]) }}
                                            </p>
                                        </div>
                                        <label for="{{ $inputId }}" class="shrink-0 cursor-pointer rounded-md px-2.5 py-1.5 text-sm font-medium text-brand-600 hover:bg-white active:bg-white dark:text-brand-400 dark:hover:bg-white/10">
                                            {{ __('Change') }}
                                        </label>
                                    </div>
                                </div>
                            @else
                                <div x-show="! uploading" class="min-w-0 space-y-3">
                                    <x-identity.camera
                                        :for="$inputId"
                                        :guide="$side['guide']"
                                        :title="$side['camera']"
                                        :hint="$side['cameraHint']"
                                    />

                                    <x-upload.picker
                                        :for="$inputId"
                                        icon="photo"
                                        :title="__('No camera? Choose a photo instead')"
                                        :hint="$selfieStep ? __('JPG or PNG up to 5 MB.') : __('JPG, PNG, or PDF up to 5 MB. Make sure your name and photo are readable.')"
                                        data-test="{{ $side['test'] }}-picker"
                                    />
                                </div>
                            @endif

                            <div x-show="problem" x-cloak role="alert" class="mt-3 flex items-start gap-2 text-sm font-medium text-red-500 dark:text-red-400">
                                <flux:icon.exclamation-triangle variant="mini" class="shrink-0" />
                                <span x-text="problem"></span>
                            </div>

                            <div x-show="! uploading">
                                <flux:error :name="$property" />
                            </div>
                        </flux:field>
                    </div>
                @endforeach
            </div>

            {{-- Hidden while a photo uploads, so there is nothing to press until every photo has arrived. --}}
            <div x-show="busy === 0" class="space-y-2">
                <flux:button type="submit" variant="primary" class="w-full sm:w-auto" data-test="upload-id">{{ $selfieStep ? __('Send selfie') : __('Upload ID') }}</flux:button>
                @if ($onFile === 0)
                    <flux:text class="text-xs">{{ __('You add your second ID here right after this one is sent.') }}</flux:text>
                @endif
            </div>
        </form>
    @endif
</div>
