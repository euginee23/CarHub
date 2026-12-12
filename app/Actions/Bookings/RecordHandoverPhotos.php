<?php

namespace App\Actions\Bookings;

use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;

class RecordHandoverPhotos
{
    /**
     * Store photos of the vehicle's condition for one stage of the handover.
     *
     * @param  array<int, UploadedFile>  $photos
     */
    public function handle(Booking $booking, HandoverStage $stage, array $photos, User $uploader): void
    {
        foreach ($photos as $photo) {
            $booking->handoverPhotos()->create([
                'stage' => $stage,
                'path' => $photo->store('handover/'.$booking->id, HandoverPhoto::DISK),
                'uploaded_by' => $uploader->id,
            ]);
        }
    }
}
