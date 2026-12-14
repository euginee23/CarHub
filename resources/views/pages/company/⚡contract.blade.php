<?php

use App\Actions\Companies\RemoveCompanyContract;
use App\Actions\Companies\UploadCompanyContract;
use App\Models\CompanyContract;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Rental contract')] class extends Component {
    use WithFileUploads;

    public ?TemporaryUploadedFile $contractFile = null;

    public bool $replacing = false;

    /**
     * The signed-in rental company.
     */
    #[Computed]
    public function company(): User
    {
        return Auth::user();
    }

    /**
     * The contract renters are asked to agree to now, if any.
     */
    #[Computed]
    public function contract(): ?CompanyContract
    {
        return $this->company->currentContract;
    }

    /**
     * Check a picked file straight away, clearing an earlier error for it.
     */
    public function updatedContractFile(): void
    {
        $this->validateOnly('contractFile', $this->contractRules(), $this->contractMessages());
    }

    /**
     * Make the uploaded file the company's contract.
     */
    public function saveContract(UploadCompanyContract $uploadCompanyContract): void
    {
        $this->validate($this->contractRules(), $this->contractMessages());

        $uploadCompanyContract->handle($this->company, $this->contractFile);

        $this->reset(['contractFile', 'replacing']);
        unset($this->contract);

        Flux::toast(variant: 'success', text: __('Contract saved. Renters now read and agree to it when they sign for a booking.'));
    }

    /**
     * Stop asking renters to agree to the company's own contract.
     */
    public function removeContract(RemoveCompanyContract $removeCompanyContract): void
    {
        $removeCompanyContract->handle($this->company);

        $this->reset(['contractFile', 'replacing']);
        unset($this->contract);

        Flux::toast(text: __('Contract removed. Renters now agree to CarHub’s terms only.'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function contractRules(): array
    {
        return [
            'contractFile' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.CompanyContract::MAX_UPLOAD_KILOBYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function contractMessages(): array
    {
        return [
            'contractFile.required' => __('Choose your contract file first.'),
            'contractFile.mimes' => __('Upload the contract as a PDF, or a JPG or PNG photo. Save a Word document as PDF first.'),
            'contractFile.max' => __('The file is too large. Keep it under :size MB.', ['size' => CompanyContract::MAX_UPLOAD_KILOBYTES / 1024]),
        ];
    }
}; ?>

<div>
    <x-app.page-header
        :title="__('Rental contract')"
        :description="__('Upload your own rental agreement. Renters read it and tick that they agree before they sign for a booking, alongside CarHub’s standard terms.')"
    />

    <x-app.content width="3xl" class="space-y-6">
        @if ($this->contract && ! $replacing)
            <flux:card class="space-y-4" data-test="current-contract">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex min-w-0 items-start gap-3">
                        <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
                            <flux:icon :name="$this->contract->isPdf() ? 'document-text' : 'photo'" />
                        </span>
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-zinc-900">{{ $this->contract->original_name }}</p>
                            <p class="text-sm text-zinc-500">
                                {{ __('Uploaded :date', ['date' => $this->contract->created_at?->format('M j, Y g:i A')]) }}
                                &middot; {{ Number::fileSize($this->contract->size) }}
                            </p>
                        </div>
                    </div>
                    <flux:badge color="emerald" icon="check-circle">{{ __('Renters agree to this') }}</flux:badge>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button size="sm" icon="eye" :href="route('company-contracts.show', $this->contract)" target="_blank" data-test="open-contract">{{ __('Open') }}</flux:button>
                    <flux:button size="sm" icon="arrow-path" wire:click="$set('replacing', true)" data-test="replace-contract">{{ __('Replace') }}</flux:button>
                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="trash"
                        wire:click="removeContract"
                        wire:confirm="{{ __('Remove your contract? New renters will agree to CarHub’s standard terms only. Bookings already signed keep the contract they agreed to.') }}"
                        data-test="remove-contract"
                    >{{ __('Remove') }}</flux:button>
                </div>
            </flux:card>
        @else
            @unless ($this->contract)
                <flux:callout icon="information-circle" data-test="no-contract">
                    <flux:callout.text>{{ __('You have not uploaded a contract. Renters currently agree to CarHub’s standard rental terms only.') }}</flux:callout.text>
                </flux:callout>
            @endunless

            <flux:card>
                <form
                    wire:submit="saveContract"
                    class="space-y-4"
                    x-data="{ contractUploading: false }"
                    x-on:livewire-upload-start="contractUploading = true"
                    x-on:livewire-upload-finish="contractUploading = false"
                    x-on:livewire-upload-error="contractUploading = false"
                    x-on:livewire-upload-cancel="contractUploading = false"
                >
                    <div>
                        <flux:heading>{{ $this->contract ? __('Replace your contract') : __('Upload your contract') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Use the agreement you already have renters sign on paper. A PDF works best; a clear photo of each page also works.') }}</flux:text>
                    </div>

                    <flux:field>
                        <input id="company-contract" type="file" wire:model="contractFile" accept="application/pdf,image/jpeg,image/png" class="peer sr-only" />
                        @if ($contractFile && ! $errors->has('contractFile'))
                            <div x-show="! contractUploading" class="flex min-w-0 items-center gap-2 rounded-lg border border-green-600/30 bg-green-50 p-3 text-sm text-green-800" data-test="picked-contract">
                                <flux:icon.check-circle variant="mini" class="shrink-0" />
                                <span class="truncate">{{ $contractFile->getClientOriginalName() }}</span>
                            </div>
                        @else
                            <x-upload.picker
                                for="company-contract"
                                icon="document-arrow-up"
                                :title="__('Choose your rental contract')"
                                :hint="__('PDF, JPG or PNG up to :size MB.', ['size' => CompanyContract::MAX_UPLOAD_KILOBYTES / 1024])"
                                x-show="! contractUploading"
                            />
                        @endif
                        <div x-show="contractUploading" x-cloak class="flex items-center gap-2 text-sm text-zinc-600"><flux:icon.loading class="size-4" /> {{ __('Uploading…') }}</div>
                        <flux:error name="contractFile" />
                    </flux:field>

                    <div class="flex justify-end gap-2">
                        @if ($this->contract)
                            <flux:button variant="ghost" wire:click="$set('replacing', false)">{{ __('Cancel') }}</flux:button>
                        @endif
                        <flux:button type="submit" variant="primary" icon="arrow-up-tray" x-bind:disabled="contractUploading" data-test="save-contract">{{ __('Save contract') }}</flux:button>
                    </div>
                </form>
            </flux:card>
        @endif

        <flux:card class="space-y-3">
            <flux:heading>{{ __('How renters see it') }}</flux:heading>
            <ul class="list-disc space-y-1.5 ps-5 text-sm text-zinc-700">
                <li>{{ __('When a renter signs for a booking with you, CarHub shows a link to your contract and asks them to tick that they read and agree to it.') }}</li>
                <li>{{ __('The signed CarHub contract records which version of your contract they agreed to.') }}</li>
                <li>{{ __('Replacing or removing it only affects bookings signed afterwards. Renters can always open the version they agreed to.') }}</li>
            </ul>
        </flux:card>
    </x-app.content>
</div>
