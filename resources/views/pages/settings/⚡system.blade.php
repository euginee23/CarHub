<?php

use App\Actions\Payments\UpdatePaymentSettings;
use App\Enums\PaymentMode;
use App\Models\Payment;
use App\Support\PaymentSettings;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('System settings')] class extends Component {
    use WithFileUploads;

    /**
     * On: renters pay by scanning the administrator's QR. Off: through PayMongo.
     */
    public bool $manualQr = false;

    public ?TemporaryUploadedFile $qrImage = null;

    public string $accountName = '';

    public string $accountNumber = '';

    public string $instructions = '';

    /**
     * Load the current payment settings.
     */
    public function mount(PaymentSettings $settings): void
    {
        $this->manualQr = $settings->mode() === PaymentMode::ManualQr;
        $this->accountName = (string) $settings->accountName();
        $this->accountNumber = (string) $settings->accountNumber();
        $this->instructions = (string) $settings->instructions();
    }

    /**
     * How renters pay now.
     */
    #[Computed]
    public function settings(): PaymentSettings
    {
        return app(PaymentSettings::class);
    }

    /**
     * QR payments renters sent that no administrator has checked yet.
     */
    #[Computed]
    public function awaitingReview(): int
    {
        return Payment::awaitingReview()->count();
    }

    /**
     * Check a picked QR image straight away, clearing an earlier error for it.
     */
    public function updatedQrImage(): void
    {
        $this->validateOnly('qrImage', $this->rules(), $this->messages());
    }

    /**
     * Save how renters pay.
     */
    public function save(UpdatePaymentSettings $updatePaymentSettings): void
    {
        $this->validate($this->rules(), $this->messages(), ['accountName' => __('account name'), 'accountNumber' => __('account number')]);

        $updatePaymentSettings->handle(
            Auth::user(),
            $this->manualQr ? PaymentMode::ManualQr : PaymentMode::PayMongo,
            $this->qrImage,
            $this->accountName,
            $this->accountNumber,
            $this->instructions,
        );

        $this->reset('qrImage');
        unset($this->settings);

        Flux::toast(variant: 'success', text: $this->manualQr
            ? __('Saved. Renters now pay by scanning your QR, and you confirm each payment on the Payments page.')
            : __('Saved. Renters now pay through PayMongo.'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'qrImage' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.PaymentSettings::MAX_QR_KILOBYTES],
            'accountName' => [Rule::requiredIf($this->manualQr), 'nullable', 'string', 'max:100'],
            'accountNumber' => ['nullable', 'string', 'max:50'],
            'instructions' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'qrImage.image' => __('Upload the QR as a JPG, PNG or WebP picture, e.g. a screenshot from GCash or Maya.'),
            'qrImage.mimes' => __('Upload the QR as a JPG, PNG or WebP picture, e.g. a screenshot from GCash or Maya.'),
            'accountName.required' => __('Enter the name on the account, so renters can check it before they pay.'),
        ];
    }
}; ?>

<div>
    <x-app.page-header :title="__('Account settings')" :description="__('Manage your profile, sign-in security, and how CarHub works.')" />

    <x-app.content width="3xl">
        <x-pages::settings.layout :heading="__('System settings')" :subheading="__('Choose how renters pay for their bookings.')">
            <form
                wire:submit="save"
                class="my-6 w-full space-y-6"
                x-data="{ qrUploading: false }"
                x-on:livewire-upload-start="qrUploading = true"
                x-on:livewire-upload-finish="qrUploading = false"
                x-on:livewire-upload-error="qrUploading = false"
                x-on:livewire-upload-cancel="qrUploading = false"
            >
                <flux:switch
                    wire:model.live="manualQr"
                    :label="__('Manual QR payments')"
                    :description="__('Renters scan your own GCash, Maya or bank QR instead of paying through PayMongo.')"
                    data-test="manual-qr-switch"
                />

                @if ($manualQr)
                    <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('CarHub cannot see these payments')" data-test="manual-qr-warning">
                        <flux:callout.text>{{ __('Renters send the reference number and a screenshot of their receipt. Check your account, then confirm or reject each payment on the Payments page. A booking is only confirmed once you do, and its car stays held while you check.') }}</flux:callout.text>
                    </flux:callout>
                @else
                    <flux:callout icon="information-circle">
                        <flux:callout.text>{{ __('Renters pay through PayMongo, which confirms bookings by itself. You can set up your QR below now and switch later.') }}</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:separator variant="subtle" />

                <div class="space-y-1">
                    <flux:heading>{{ __('Your QR code') }}</flux:heading>
                    <flux:text>{{ __('Save the QR from GCash or Maya (“Receive money” › “Download QR”) or your bank app, and upload it here. Renters see it at checkout with the amount to pay.') }}</flux:text>
                </div>

                <flux:field>
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                        @if ($qrImage && ! $errors->has('qrImage') && $qrImage->isPreviewable())
                            <img src="{{ $qrImage->temporaryUrl() }}" alt="{{ __('New QR code') }}" class="size-40 shrink-0 rounded-xl border border-green-600/40 object-contain p-1" data-test="new-qr-preview" />
                        @elseif ($this->settings->hasQr())
                            <img src="{{ route('payments.qr-code', ['v' => substr(md5((string) $this->settings->qrPath()), 0, 8)]) }}" alt="{{ __('Current QR code') }}" class="size-40 shrink-0 rounded-xl border border-zinc-200 object-contain p-1" data-test="current-qr" />
                        @endif

                        <div class="min-w-0 flex-1 space-y-2">
                            <input id="payment-qr" type="file" wire:model="qrImage" accept="image/jpeg,image/png,image/webp" class="peer sr-only" />
                            <x-upload.picker
                                for="payment-qr"
                                icon="qr-code"
                                :title="$this->settings->hasQr() ? __('Choose a new QR code') : __('Choose your QR code')"
                                :hint="__('JPG, PNG or WebP up to :size MB.', ['size' => PaymentSettings::MAX_QR_KILOBYTES / 1024])"
                                x-show="! qrUploading"
                            />
                            <div x-show="qrUploading" x-cloak class="flex items-center gap-2 text-sm text-zinc-600"><flux:icon.loading class="size-4" /> {{ __('Uploading…') }}</div>
                        </div>
                    </div>
                    <flux:error name="qrImage" />
                </flux:field>

                <flux:input wire:model="accountName" :label="__('Account name')" :description="__('As it shows in GCash, Maya or your bank, so renters can check it before they pay.')" data-test="account-name" />
                <flux:input wire:model="accountNumber" :label="__('Account or mobile number')" :badge="__('Optional')" data-test="account-number" />
                <flux:textarea wire:model="instructions" :label="__('Instructions for renters')" :badge="__('Optional')" rows="3" :placeholder="__('e.g. Write your booking reference in the message.')" data-test="instructions" />

                <div class="flex flex-wrap items-center justify-between gap-3">
                    @if ($this->awaitingReview > 0)
                        <flux:link :href="route('admin.payments.index')" wire:navigate class="text-sm" data-test="payments-to-check">
                            {{ trans_choice(':count payment is waiting for you to check|:count payments are waiting for you to check', $this->awaitingReview, ['count' => $this->awaitingReview]) }}
                        </flux:link>
                    @else
                        <span></span>
                    @endif
                    <flux:button type="submit" variant="primary" x-bind:disabled="qrUploading" data-test="save-payment-settings">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </x-pages::settings.layout>
    </x-app.content>
</div>
