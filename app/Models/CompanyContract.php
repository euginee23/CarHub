<?php

namespace App\Models;

use Database\Factories\CompanyContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A rental company's own contract, uploaded as a PDF or photo. Renters read and
 * agree to it at checkout, next to CarHub's terms. A replaced or removed contract
 * is retired, not deleted, so renters who agreed to it can still open it.
 *
 * @property int $id
 * @property int $company_id
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size
 * @property Carbon|null $retired_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $company
 */
#[Fillable(['path', 'original_name', 'mime_type', 'size'])]
class CompanyContract extends Model
{
    /** @use HasFactory<CompanyContractFactory> */
    use HasFactory;

    /**
     * The private disk contracts are kept on; they are only streamed to people allowed to read them.
     */
    public const string DISK = 'local';

    /**
     * The largest file a company may upload, in kilobytes (PHP allows 10 MB).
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
            'retired_at' => 'datetime',
            'size' => 'integer',
        ];
    }

    /**
     * The rental company the contract belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_id');
    }

    /**
     * Only contracts renters are agreeing to now.
     *
     * @param  Builder<CompanyContract>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('retired_at');
    }

    /**
     * Whether the file is a PDF (otherwise it is a photo).
     */
    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }
}
