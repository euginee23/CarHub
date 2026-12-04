<?php

namespace App\Enums;

/**
 * Where the rental company's share of a paid booking stands. CarHub holds it
 * until the renter confirms they have the vehicle; an administrator then
 * releases it to the rental company by hand. If renter and rental company
 * fall out (wrong or broken vehicle), an administrator refunds the renter
 * instead, and the rental company is not paid.
 *
 * Held → Ready → Released. A renter with a problem asks for a refund
 * (Disputed), which an administrator grants (Refunded) or declines (back to
 * Held/Ready). An administrator can also refund straight from Held or Ready.
 */
enum PayoutStatus: string
{
    case Held = 'held';
    case Ready = 'ready';
    case Disputed = 'disputed';
    case Released = 'released';
    case Refunded = 'refunded';

    /**
     * The human-readable name of the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Held => __('Held by CarHub'),
            self::Ready => __('Ready to release'),
            self::Disputed => __('Refund requested'),
            self::Released => __('Released'),
            self::Refunded => __('Refunded to renter'),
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
            self::Disputed => 'orange',
            self::Released => 'green',
            self::Refunded => 'red',
        };
    }
}
