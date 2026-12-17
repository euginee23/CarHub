<?php

namespace App\Enums;

/**
 * Where a rental company's request for GPS trackers stands.
 */
enum TrackerRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    /**
     * The human-readable name of the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Waiting for CarHub'),
            self::Approved => __('Approved'),
            self::Declined => __('Declined'),
            self::Cancelled => __('Cancelled'),
        };
    }

    /**
     * The Flux badge colour used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'amber',
            self::Approved => 'green',
            self::Declined => 'red',
            self::Cancelled => 'zinc',
        };
    }
}
