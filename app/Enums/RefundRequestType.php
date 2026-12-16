<?php

namespace App\Enums;

/**
 * Why a renter who paid, but does not have the car yet, asks CarHub for their money back.
 */
enum RefundRequestType: string
{
    /**
     * Something came up before pickup, so the renter can no longer use the booking.
     */
    case Emergency = 'emergency';

    /**
     * The rental company never handed the car over.
     */
    case CarNotReceived = 'car_not_received';

    /**
     * The car handed over is not the one booked, or does not work.
     */
    case WrongOrBrokenCar = 'wrong_or_broken_car';

    case Other = 'other';

    /**
     * The short name, shown on badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Emergency => __('Emergency'),
            self::CarNotReceived => __('Did not get the car'),
            self::WrongOrBrokenCar => __('Wrong or broken car'),
            self::Other => __('Something else'),
        };
    }

    /**
     * What the renter is choosing, in their own words.
     */
    public function description(): string
    {
        return match ($this) {
            self::Emergency => __('I have an emergency and can no longer use this booking.'),
            self::CarNotReceived => __('I did not get the car.'),
            self::WrongOrBrokenCar => __('The car is the wrong one, or it is broken.'),
            self::Other => __('Something else happened.'),
        };
    }

    /**
     * The badge colour for the request.
     */
    public function color(): string
    {
        return match ($this) {
            self::Emergency => 'red',
            self::CarNotReceived, self::WrongOrBrokenCar => 'orange',
            self::Other => 'zinc',
        };
    }
}
