<?php

namespace App\Enums;

/**
 * How renters pay at checkout, switched by an administrator in System settings.
 */
enum PaymentMode: string
{
    /** Through PayMongo's hosted checkout, which tells CarHub when the money arrives. */
    case PayMongo = 'paymongo';

    /** By scanning the administrator's own QR; an administrator confirms each payment. */
    case ManualQr = 'manual_qr';

    /**
     * The human-readable name of the mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::PayMongo => __('PayMongo'),
            self::ManualQr => __('Manual QR'),
        };
    }
}
