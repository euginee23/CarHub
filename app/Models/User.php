<?php

namespace App\Models;

use App\Actions\Fortify\SendEmailCode;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\EmailCodePurpose;
use App\Enums\IdentityStatus;
use App\Enums\UserRole;
use App\Support\TransferAccount;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string|null $address
 * @property Carbon|null $birthdate
 * @property string|null $emergency_contact_name
 * @property string|null $emergency_contact_phone
 * @property string|null $emergency_contact_relationship
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property UserRole $role
 * @property Carbon|null $company_verified_at
 * @property string|null $company_name
 * @property string|null $company_address
 * @property string|null $payout_method Where CarHub sends the company's payouts: gcash, maya or bank (App\Enums\TransferMethod).
 * @property string|null $payout_account_name
 * @property string|null $payout_account_number
 * @property string|null $payout_bank_name
 * @property Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Vehicle> $vehicles
 * @property-read Collection<int, GpsDevice> $trackers
 * @property-read Collection<int, TrackerRequest> $trackerRequests
 * @property-read Collection<int, CompanyApplication> $companyApplications
 * @property-read CompanyApplication|null $latestCompanyApplication
 * @property-read Collection<int, Booking> $bookings
 * @property-read Collection<int, Booking> $companyBookings
 * @property-read CompanyContract|null $currentContract
 * @property-read Collection<int, CompanyContract> $contracts
 * @property-read Collection<int, EmailCode> $emailCodes
 * @property-read Collection<int, VerificationDocument> $identityDocuments
 * @property-read RenterPreference|null $renterPreference
 */
#[Fillable(['name', 'email', 'phone', 'address', 'birthdate', 'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * How many different government IDs a renter must have approved.
     */
    public const int REQUIRED_IDENTITY_DOCUMENTS = 2;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'renter',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'birthdate' => 'date',
            'password' => 'hashed',
            'role' => UserRole::class,
            'company_verified_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    /**
     * The vehicles this user lists as a rental company.
     *
     * @return HasMany<Vehicle, $this>
     */
    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class, 'company_id');
    }

    /**
     * The GPS trackers given to this user as a rental company.
     *
     * @return HasMany<GpsDevice, $this>
     */
    public function trackers(): HasMany
    {
        return $this->hasMany(GpsDevice::class, 'company_id');
    }

    /**
     * The GPS trackers this rental company has asked CarHub for.
     *
     * @return HasMany<TrackerRequest, $this>
     */
    public function trackerRequests(): HasMany
    {
        return $this->hasMany(TrackerRequest::class, 'company_id');
    }

    /**
     * Every rental company application this user has submitted.
     *
     * @return HasMany<CompanyApplication, $this>
     */
    public function companyApplications(): HasMany
    {
        return $this->hasMany(CompanyApplication::class);
    }

    /**
     * The user's most recent rental company application.
     *
     * @return HasOne<CompanyApplication, $this>
     */
    public function latestCompanyApplication(): HasOne
    {
        return $this->hasOne(CompanyApplication::class)->latestOfMany();
    }

    /**
     * The bookings this user has made as a renter.
     *
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'renter_id');
    }

    /**
     * The bookings made on this user's vehicles.
     *
     * @return HasMany<Booking, $this>
     */
    public function companyBookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'company_id');
    }

    /**
     * The contract this rental company asks renters to agree to now, if it uploaded one.
     *
     * @return HasOne<CompanyContract, $this>
     */
    public function currentContract(): HasOne
    {
        return $this->hasOne(CompanyContract::class, 'company_id')->ofMany(['id' => 'max'], fn ($query) => $query->whereNull('retired_at'));
    }

    /**
     * Whether this account is asked for emailed codes: renters and rental companies,
     * while email codes are on (carhub.auth.email_codes). Administrators are not,
     * because their CarHub address is only a name with no inbox behind it.
     */
    public function usesEmailCodes(): bool
    {
        return (bool) config('carhub.auth.email_codes') && ! $this->isAdmin();
    }

    /**
     * Whether the user confirmed their email address. Only asked of accounts that
     * use email codes; every other account counts as verified.
     */
    public function hasVerifiedEmail(): bool
    {
        return ! $this->usesEmailCodes() || $this->email_verified_at !== null;
    }

    /**
     * Email a six-digit code to confirm the address, instead of a link.
     */
    public function sendEmailVerificationNotification(): void
    {
        if (! $this->usesEmailCodes()) {
            return;
        }

        try {
            app(SendEmailCode::class)->handle($this, EmailCodePurpose::Verify);
        } catch (ValidationException) {
            // Sent less than a minute ago, or mail failed: the verify page offers "Send a new code".
        }
    }

    /**
     * The one-time codes emailed to this user.
     *
     * @return HasMany<EmailCode, $this>
     */
    public function emailCodes(): HasMany
    {
        return $this->hasMany(EmailCode::class);
    }

    /**
     * Every contract this rental company has uploaded, including replaced ones.
     *
     * @return HasMany<CompanyContract, $this>
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(CompanyContract::class, 'company_id');
    }

    /**
     * What this renter has said they look for in a vehicle.
     *
     * @return HasOne<RenterPreference, $this>
     */
    public function renterPreference(): HasOne
    {
        return $this->hasOne(RenterPreference::class);
    }

    /**
     * The government IDs this user has submitted to verify their identity as a renter.
     *
     * @return MorphMany<VerificationDocument, $this>
     */
    public function identityDocuments(): MorphMany
    {
        return $this->morphMany(VerificationDocument::class, 'documentable');
    }

    /**
     * Whether an administrator has approved at least two different kinds of
     * government ID for this user — the two-valid-ID requirement for renting.
     */
    public function hasVerifiedIdentity(): bool
    {
        return $this->identityDocuments()
            ->whereIn('type', DocumentType::governmentIds())
            ->where('status', DocumentStatus::Approved)
            ->distinct()
            ->count('type') >= self::REQUIRED_IDENTITY_DOCUMENTS;
    }

    /**
     * Whether a renter has filled in what rental companies and CarHub need to know
     * about them: a mobile number, home address, birthdate, and someone to call in
     * an emergency.
     */
    public function hasCompleteRenterProfile(): bool
    {
        return filled($this->phone)
            && filled($this->address)
            && $this->birthdate !== null
            && filled($this->emergency_contact_name)
            && filled($this->emergency_contact_phone);
    }

    /**
     * Whether a renter may use the renting area: profile set up and two IDs approved.
     */
    public function isReadyToRent(): bool
    {
        return $this->hasCompleteRenterProfile() && $this->hasVerifiedIdentity();
    }

    /**
     * Whether the user has a selfie holding their ID awaiting review or approved.
     */
    public function hasIdentitySelfieOnFile(): bool
    {
        return $this->identityDocuments()
            ->where('type', DocumentType::Selfie)
            ->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved])
            ->exists();
    }

    /**
     * Where the renter stands on the two-valid-ID requirement: approved once two
     * different IDs are approved, pending while two are on file with a selfie and
     * awaiting review, and not uploaded until then (a rejected ID or selfie must be
     * replaced).
     */
    public function identityStatus(): IdentityStatus
    {
        $governmentIds = $this->identityDocuments()->whereIn('type', DocumentType::governmentIds());

        return IdentityStatus::fromCounts(
            approved: (clone $governmentIds)->where('status', DocumentStatus::Approved)->distinct()->count('type'),
            onFile: (clone $governmentIds)->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved])->distinct()->count('type'),
            selfieOnFile: $this->hasIdentitySelfieOnFile(),
        );
    }

    /**
     * Only renters at the given stage of ID verification.
     *
     * @param  Builder<User>  $query
     */
    public function scopeWithIdentityStatus(Builder $query, IdentityStatus $status): void
    {
        $required = self::REQUIRED_IDENTITY_DOCUMENTS;
        $approved = fn (Builder $documents) => $documents->whereIn('type', DocumentType::governmentIds())->where('status', DocumentStatus::Approved);
        $onFile = fn (Builder $documents) => $documents->whereIn('type', DocumentType::governmentIds())->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved]);
        $selfie = fn (Builder $documents) => $documents->where('type', DocumentType::Selfie)->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved]);

        $query->where('role', UserRole::Renter);

        match ($status) {
            IdentityStatus::Approved => $query->whereHas('identityDocuments', $approved, '>=', $required),
            IdentityStatus::Pending => $query->whereHas('identityDocuments', $onFile, '>=', $required)
                ->whereHas('identityDocuments', $approved, '<', $required)
                ->whereHas('identityDocuments', $selfie),
            IdentityStatus::NotUploaded => $query->whereHas('identityDocuments', $approved, '<', $required)
                ->where(fn (Builder $query) => $query
                    ->whereHas('identityDocuments', $onFile, '<', $required)
                    ->orWhereDoesntHave('identityDocuments', $selfie)),
        };
    }

    /**
     * Whether this is an administrator account, which runs the platform.
     */
    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /**
     * Whether this is a rental company account, which lists vehicles.
     */
    public function isCompany(): bool
    {
        return $this->role === UserRole::Company;
    }

    /**
     * Whether this is a renter account, which books vehicles.
     */
    public function isRenter(): bool
    {
        return $this->role === UserRole::Renter;
    }

    /**
     * Where CarHub sends this rental company's payouts, once it has said.
     */
    public function payoutAccount(): ?TransferAccount
    {
        return TransferAccount::fromParts($this->payout_method, $this->payout_account_name, $this->payout_account_number, $this->payout_bank_name);
    }

    /**
     * Record where CarHub should send this rental company's payouts.
     */
    public function setPayoutAccount(TransferAccount $account): void
    {
        $this->forceFill([
            'payout_method' => $account->method->value,
            'payout_account_name' => $account->accountName,
            'payout_account_number' => $account->accountNumber,
            'payout_bank_name' => $account->bankName,
        ])->save();
    }

    /**
     * Determine whether the user is a rental company who has been verified to list vehicles.
     */
    public function isVerifiedCompany(): bool
    {
        return $this->isCompany() && $this->company_verified_at !== null;
    }

    /**
     * The name shown to other people: a verified rental company's business name,
     * or the account holder's own name.
     */
    public function displayName(): string
    {
        return $this->company_name ?: $this->name;
    }

    /**
     * Determine whether the user's account has been suspended.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->displayName(), true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
