<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Services\Payments\ManualGateway;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One attempt to pay for a booking through the payment gateway.
 *
 * @property int $id
 * @property string $reference
 * @property int $booking_id
 * @property PaymentMethod|null $method Chosen on the gateway's checkout page, so only known once paid.
 * @property int $amount In centavos.
 * @property string $currency
 * @property PaymentStatus $status
 * @property string $provider
 * @property string|null $provider_checkout_id
 * @property string|null $provider_payment_intent_id
 * @property string|null $provider_payment_id
 * @property string|null $payer_reference The reference number on the renter's receipt, for a manual QR payment.
 * @property string|null $proof_path The renter's receipt screenshot on PROOF_DISK, for a manual QR payment.
 * @property int|null $reviewed_by The administrator who approved or rejected a manual QR payment.
 * @property Carbon|null $reviewed_at
 * @property string|null $checkout_url
 * @property Carbon|null $paid_at
 * @property string|null $failure_reason
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read User|null $reviewer
 */
#[Fillable(['method', 'amount', 'currency', 'provider'])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * The private disk receipt screenshots are kept on; only the renter and administrators can open them.
     */
    public const string PROOF_DISK = 'local';

    /**
     * The largest receipt screenshot a renter may upload, in kilobytes.
     */
    public const int MAX_PROOF_KILOBYTES = 5120;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'currency' => 'PHP',
    ];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            $payment->reference ??= 'PAY-'.Str::upper(Str::random(10));
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount' => 'integer',
            'status' => PaymentStatus::class,
            'paid_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    /**
     * Use the public reference in URLs instead of the sequential ID.
     */
    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /**
     * The booking being paid for.
     *
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * The administrator who approved or rejected a manual QR payment.
     *
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Manual QR payments a renter sent that no administrator has checked yet.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeAwaitingReview(Builder $query): void
    {
        $query->where('provider', ManualGateway::NAME)->where('status', PaymentStatus::Pending);
    }

    /**
     * Whether the renter paid by scanning the administrator's QR, which only an administrator can confirm.
     */
    public function isManual(): bool
    {
        return $this->provider === ManualGateway::NAME;
    }

    /**
     * Whether this is a manual QR payment still waiting for an administrator to check it.
     */
    public function isAwaitingReview(): bool
    {
        return $this->isManual() && $this->isPending();
    }

    /**
     * The amount in pesos, for display.
     */
    public function amountInPesos(): float
    {
        return $this->amount / 100;
    }

    /**
     * How the renter paid, for display.
     */
    public function methodLabel(): string
    {
        return $this->method?->label() ?? '—';
    }

    /**
     * Whether the payment is still waiting on the renter.
     */
    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    /**
     * Whether the gateway may still report money for this payment: it is pending,
     * or CarHub gave up on it while the renter could still have paid.
     */
    public function canStillSettle(): bool
    {
        return in_array($this->status, [PaymentStatus::Pending, PaymentStatus::Expired], true);
    }
}
