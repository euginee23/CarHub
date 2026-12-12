<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\HandoverPhoto;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HandoverPhotoController extends Controller
{
    /**
     * Stream a photo of a rented vehicle's condition to the renter, the rental
     * company, or an administrator.
     */
    public function show(Booking $booking, HandoverPhoto $handoverPhoto): StreamedResponse
    {
        Gate::authorize('view', $booking);

        $disk = Storage::disk(HandoverPhoto::DISK);

        abort_unless($disk->exists($handoverPhoto->path), 404);

        return $disk->response($handoverPhoto->path, headers: [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
