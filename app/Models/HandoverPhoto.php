<?php

namespace App\Models;

use App\Enums\HandoverStage;
use Database\Factories\HandoverPhotoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A photo of a rented vehicle's condition, taken at pickup or return, kept as
 * evidence in case the renter and rental company disagree about damage.
 *
 * @property int $id
 * @property int $booking_id
 * @property HandoverStage $stage
 * @property string $path
 * @property int|null $uploaded_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read User|null $uploader
 */
#[Fillable(['stage', 'path', 'uploaded_by'])]
class HandoverPhoto extends Model
{
    /** @use HasFactory<HandoverPhotoFactory> */
    use HasFactory;

    /**
     * The storage disk the photos are kept on. It is private, so they are only
     * reachable through the authorized handover photo route.
     */
    public const string DISK = 'local';

    /**
     * The most photos one side can add at one stage.
     */
    public const int MAX_PER_STAGE = 8;

    /**
     * The largest photo that can be uploaded, in kilobytes (8 MB).
     */
    public const int MAX_UPLOAD_KILOBYTES = 8192;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => HandoverStage::class,
        ];
    }

    /**
     * The booking the photo was taken for.
     *
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * Who took the photo.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
