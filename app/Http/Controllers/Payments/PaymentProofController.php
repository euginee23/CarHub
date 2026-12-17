<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentProofController extends Controller
{
    /**
     * Stream the receipt screenshot a renter sent with a QR payment, to that
     * renter and to the administrators who check it.
     */
    public function __invoke(Request $request, Payment $payment): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->isAdmin() || $user->id === $payment->booking->renter_id), 403);

        $disk = Storage::disk(Payment::PROOF_DISK);

        abort_unless($payment->proof_path !== null && $disk->exists($payment->proof_path), 404);

        return $disk->response($payment->proof_path, headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
