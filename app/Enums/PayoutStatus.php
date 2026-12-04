<?php

namespace App\Enums;

/**
 * Where the rental company's share of a paid booking stands. CarHub holds it
 * until the renter confirms they have the vehicle; an administrator then
 * releases it to the rental company by hand.
 *
 * Held → Ready → Released
 */
enum PayoutStatus: string
{
    case Held = 'held';
    case Ready = 'ready';
    case Released = 'released';

    /**
     * The human-readable name of the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Held => __('Held by CarHub'),
            self::Ready => __('Ready to release'),
            self::Released => __('Released'),
        };
    }

    /**
     * The Flux badge colour used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Held => 'amber',
            self::Ready => 'blue',
            self::Released => 'green',
        };
    }
}
