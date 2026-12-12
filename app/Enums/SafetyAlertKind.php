<?php

namespace App\Enums;

/**
 * What a renter needs help with when they press the safety button on a trip.
 */
enum SafetyAlertKind: string
{
    /**
     * An accident, injury, or threat: call emergency services first.
     */
    case Emergency = 'emergency';

    /**
     * The vehicle broke down, has a flat tyre, or will not start.
     */
    case Breakdown = 'breakdown';

    /**
     * The renter feels unsafe, for example with the vehicle or the handover.
     */
    case Unsafe = 'unsafe';

    /**
     * The human-readable name of the alert.
     */
    public function label(): string
    {
        return match ($this) {
            self::Emergency => __('Emergency'),
            self::Breakdown => __('Breakdown'),
            self::Unsafe => __('Feeling unsafe'),
        };
    }

    /**
     * What the renter is choosing, as shown on the button.
     */
    public function description(): string
    {
        return match ($this) {
            self::Emergency => __('Accident, injury, or someone threatening you.'),
            self::Breakdown => __('The car broke down, has a flat tyre, or will not start.'),
            self::Unsafe => __('Something feels wrong and you want CarHub to know.'),
        };
    }

    /**
     * The badge colour for the alert.
     */
    public function color(): string
    {
        return match ($this) {
            self::Emergency => 'red',
            self::Breakdown => 'amber',
            self::Unsafe => 'orange',
        };
    }
}
