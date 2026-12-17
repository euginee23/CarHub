<?php

namespace App\Support;

use App\Enums\PaymentMode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * How renters pay, as an administrator set it in System settings: through
 * PayMongo, or by scanning the administrator's own GCash, Maya or bank QR.
 * Values are read once per instance.
 */
class PaymentSettings
{
    /**
     * The private disk the QR image is kept on; it is only streamed to signed-in users.
     */
    public const string QR_DISK = 'local';

    /**
     * The largest QR image an administrator may upload, in kilobytes.
     */
    public const int MAX_QR_KILOBYTES = 5120;

    public const string MODE = 'payments.mode';

    public const string QR_PATH = 'payments.manual_qr_path';

    public const string ACCOUNT_NAME = 'payments.manual_account_name';

    public const string ACCOUNT_NUMBER = 'payments.manual_account_number';

    public const string INSTRUCTIONS = 'payments.manual_instructions';

    /**
     * @var array<string, string|null>|null
     */
    protected ?array $values = null;

    /**
     * The chosen mode; PayMongo until an administrator switches.
     */
    public function mode(): PaymentMode
    {
        return PaymentMode::tryFrom((string) $this->get(self::MODE)) ?? PaymentMode::PayMongo;
    }

    /**
     * Whether renters pay by scanning the administrator's QR. Only when its image is there to show.
     */
    public function usesManualQr(): bool
    {
        return $this->mode() === PaymentMode::ManualQr && $this->hasQr();
    }

    /**
     * Whether a QR image has been uploaded and is still on disk.
     */
    public function hasQr(): bool
    {
        $path = $this->qrPath();

        return $path !== null && Storage::disk(self::QR_DISK)->exists($path);
    }

    /**
     * The uploaded QR image's path on QR_DISK.
     */
    public function qrPath(): ?string
    {
        return $this->get(self::QR_PATH);
    }

    /**
     * The name renters see on the QR's account, to check before they pay.
     */
    public function accountName(): ?string
    {
        return $this->get(self::ACCOUNT_NAME);
    }

    /**
     * The account or mobile number, shown under the QR.
     */
    public function accountNumber(): ?string
    {
        return $this->get(self::ACCOUNT_NUMBER);
    }

    /**
     * Anything else the administrator wants renters to know before paying.
     */
    public function instructions(): ?string
    {
        return $this->get(self::INSTRUCTIONS);
    }

    /**
     * Save the given settings; a blank value clears one.
     *
     * @param  array<string, string|null>  $values  Keyed by the constants above.
     */
    public function put(array $values, User $editor): void
    {
        foreach ($values as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => filled($value) ? $value : null, 'updated_by' => $editor->id]);
        }

        $this->values = null;
    }

    /**
     * One stored value, or null when it was never set.
     */
    protected function get(string $key): ?string
    {
        $this->values ??= Setting::where('key', 'like', 'payments.%')->pluck('value', 'key')->all();

        $value = $this->values[$key] ?? null;

        return filled($value) ? (string) $value : null;
    }
}
