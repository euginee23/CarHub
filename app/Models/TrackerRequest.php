<?php

namespace App\Models;

use App\Enums\TrackerRequestStatus;
use Database\Factories\TrackerRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A rental company asking CarHub's administrators for GPS trackers to fit to
 * its vehicles. Administrators approve or decline it, then give the trackers
 * out on the admin Trackers page.
 *
 * @property int $id
 * @property int $company_id
 * @property string|null $company_name The company name given with the request.
 * @property string|null $company_address The complete address the trackers go to.
 * @property int $quantity
 * @property array<int, int>|null $vehicle_ids The vehicles the company wants trackers for, if it named any.
 * @property string|null $note
 * @property TrackerRequestStatus $status
 * @property string|null $answer_note What the administrator told the company.
 * @property int|null $answered_by
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $company
 * @property-read User|null $answerer
 */
#[Fillable(['company_name', 'company_address', 'quantity', 'vehicle_ids', 'note'])]
class TrackerRequest extends Model
{
    /** @use HasFactory<TrackerRequestFactory> */
    use HasFactory;

    /**
     * The most trackers one request can ask for.
     */
    public const int MAX_QUANTITY = 20;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'vehicle_ids' => 'array',
            'status' => TrackerRequestStatus::class,
            'answered_at' => 'datetime',
        ];
    }

    /**
     * The rental company asking.
     *
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    /**
     * The administrator who approved or declined the request.
     *
     * @return BelongsTo<User, $this>
     */
    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    /**
     * Whether the request still waits for an administrator.
     */
    public function isPending(): bool
    {
        return $this->status === TrackerRequestStatus::Pending;
    }

    /**
     * The vehicles the company named, still among its own.
     *
     * @return Collection<int, Vehicle>
     */
    public function vehicles(): Collection
    {
        if (empty($this->vehicle_ids)) {
            return new Collection;
        }

        return Vehicle::query()
            ->where('company_id', $this->company_id)
            ->whereIn('id', $this->vehicle_ids)
            ->orderBy('brand')
            ->orderBy('model')
            ->get();
    }

    /**
     * Only requests still waiting for an administrator.
     *
     * @param  Builder<TrackerRequest>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', TrackerRequestStatus::Pending);
    }
}
