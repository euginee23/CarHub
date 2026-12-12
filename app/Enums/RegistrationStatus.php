<?php

namespace App\Enums;

/**
 * Where a vehicle's LTO registration (plate number and OR/CR) stands, as checked
 * by an administrator against the uploaded OR/CR.
 */
enum RegistrationStatus: string
{
    case Missing = 'missing';
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Expired = 'expired';

    /**
     * The human-readable name of the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Missing => __('No OR/CR yet'),
            self::Pending => __('OR/CR awaiting check'),
            self::Verified => __('Registration verified'),
            self::Rejected => __('OR/CR not accepted'),
            self::Expired => __('Registration expired'),
        };
    }

    /**
     * The Flux badge colour used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Missing => 'zinc',
            self::Pending => 'amber',
            self::Verified => 'green',
            self::Rejected, self::Expired => 'red',
        };
    }
}
