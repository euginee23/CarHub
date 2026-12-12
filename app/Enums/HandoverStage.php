<?php

namespace App\Enums;

/**
 * When a photo of the vehicle's condition was taken.
 */
enum HandoverStage: string
{
    /**
     * By the rental company, as it hands the keys over.
     */
    case Pickup = 'pickup';

    /**
     * By the renter, as they leave the vehicle back with the company.
     */
    case RenterReturn = 'renter_return';

    /**
     * By the rental company, as it inspects the vehicle it got back.
     */
    case Return = 'return';

    /**
     * The human-readable name of the stage.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pickup => __('At pickup'),
            self::RenterReturn => __('Left by the renter'),
            self::Return => __('At return inspection'),
        };
    }
}
