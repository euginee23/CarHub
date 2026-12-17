<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Support\PaymentSettings;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentQrCodeController extends Controller
{
    /**
     * Stream the QR an administrator uploaded in System settings, which renters
     * scan to pay while payments are switched to manual QR.
     */
    public function __invoke(PaymentSettings $settings): StreamedResponse
    {
        abort_unless($settings->hasQr(), 404);

        return Storage::disk(PaymentSettings::QR_DISK)->response((string) $settings->qrPath(), headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
