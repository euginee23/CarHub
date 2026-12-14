<?php

namespace App\Enums;

/**
 * How CarHub sends money out: a rental company's payout, or a renter's refund.
 * CarHub sends it by hand, since the payment provider has no payouts here.
 */
enum TransferMethod: string
{
    case Gcash = 'gcash';
    case Maya = 'maya';
    case Bank = 'bank';

    /**
     * The human-readable name of the method.
     */
    public function label(): string
    {
        return match ($this) {
            self::Gcash => __('GCash'),
            self::Maya => __('Maya'),
            self::Bank => __('Bank transfer'),
        };
    }

    /**
     * Whether the account is a mobile wallet, identified by a phone number.
     */
    public function isWallet(): bool
    {
        return $this !== self::Bank;
    }
}
