<?php

namespace App\Models;

use App\Enums\EmailCodePurpose;
use Database\Factories\EmailCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A one-time six-digit code emailed to a user. Only a keyed hash of the code is
 * stored, it expires after a few minutes, and it allows a few wrong guesses.
 *
 * @property int $id
 * @property int $user_id
 * @property EmailCodePurpose $purpose
 * @property string $code_hash
 * @property Carbon $expires_at
 * @property int $attempts
 * @property Carbon|null $used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
#[Fillable(['purpose', 'code_hash', 'expires_at'])]
class EmailCode extends Model
{
    /** @use HasFactory<EmailCodeFactory> */
    use HasFactory;

    /**
     * How many wrong guesses a code allows before a new one must be sent.
     */
    public const int MAX_ATTEMPTS = 5;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => EmailCodePurpose::class,
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * The user the code was sent to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The stored form of a code: keyed with the app key, so a leaked table does not reveal codes.
     */
    public static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * Whether the code can still be used.
     */
    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture() && $this->attempts < self::MAX_ATTEMPTS;
    }
}
