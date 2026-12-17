<?php

namespace App\Actions\Payments;

use App\Enums\PaymentMode;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\PaymentSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class UpdatePaymentSettings
{
    public function __construct(protected PaymentSettings $settings) {}

    /**
     * Choose how renters pay. Manual QR needs the QR image and the account name
     * renters check before paying, because checkout shows them. A new image
     * replaces the old one. Bookings already paying through PayMongo keep
     * settling there; only payments started after the switch use the new mode.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(
        User $administrator,
        PaymentMode $mode,
        ?UploadedFile $qrImage = null,
        ?string $accountName = null,
        ?string $accountNumber = null,
        ?string $instructions = null,
    ): PaymentSettings {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can change how renters pay.'));
        }

        $accountName = $this->clean($accountName);

        if ($mode === PaymentMode::ManualQr && $qrImage === null && ! $this->settings->hasQr()) {
            throw ValidationException::withMessages(['qrImage' => __('Upload the QR code renters will scan before switching to manual QR payments.')]);
        }

        if ($mode === PaymentMode::ManualQr && $accountName === null) {
            throw ValidationException::withMessages(['accountName' => __('Enter the name on the account, so renters can check it before they pay.')]);
        }

        $previousMode = $this->settings->mode();
        $previousQr = $this->settings->qrPath();
        $newQr = $qrImage?->store('payment-qr', PaymentSettings::QR_DISK);

        $this->settings->put([
            PaymentSettings::MODE => $mode->value,
            PaymentSettings::ACCOUNT_NAME => $accountName,
            PaymentSettings::ACCOUNT_NUMBER => $this->clean($accountNumber),
            PaymentSettings::INSTRUCTIONS => $this->clean($instructions),
            ...($newQr ? [PaymentSettings::QR_PATH => $newQr] : []),
        ], $administrator);

        if ($newQr && $previousQr && $previousQr !== $newQr) {
            Storage::disk(PaymentSettings::QR_DISK)->delete($previousQr);
        }

        ActivityLogger::record(
            'settings.payments',
            $previousMode === $mode
                ? __('Payment settings updated (renters pay by :mode).', ['mode' => $mode->label()])
                : __('Payments switched from :from to :to.', ['from' => $previousMode->label(), 'to' => $mode->label()]),
            properties: ['mode' => $mode->value, 'qr_replaced' => (bool) $newQr],
            actor: $administrator,
        );

        return $this->settings;
    }

    /**
     * Trim a typed value, treating an empty one as not set.
     */
    protected function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
