<?php

namespace App\Support;

use App\Enums\TransferMethod;

/**
 * Where CarHub sends money: a GCash or Maya number, or a bank account, and
 * whose name it is under.
 */
final readonly class TransferAccount
{
    public function __construct(
        public TransferMethod $method,
        public string $accountName,
        public string $accountNumber,
        public ?string $bankName = null,
    ) {}

    /**
     * Build an account from stored columns, or null when it is incomplete.
     */
    public static function fromParts(?string $method, ?string $accountName, ?string $accountNumber, ?string $bankName = null): ?self
    {
        $method = TransferMethod::tryFrom((string) $method);

        if ($method === null || blank($accountName) || blank($accountNumber)) {
            return null;
        }

        return new self($method, (string) $accountName, (string) $accountNumber, $method === TransferMethod::Bank ? $bankName : null);
    }

    /**
     * Where the money goes, e.g. "GCash 09171234567 (Juan Dela Cruz)". Masked,
     * only the last four digits show, for messages that leave CarHub.
     */
    public function describe(bool $masked = false): string
    {
        $number = $masked ? $this->maskedNumber() : $this->accountNumber;
        $where = $this->method === TransferMethod::Bank
            ? __(':bank account :number', ['bank' => $this->bankName ?: __('Bank'), 'number' => $number])
            : $this->method->label().' '.$number;

        return $where.' ('.$this->accountName.')';
    }

    /**
     * The account number with all but its last four digits hidden.
     */
    public function maskedNumber(): string
    {
        $digits = preg_replace('/\D/', '', $this->accountNumber) ?? '';

        return str_repeat('•', max(0, min(4, strlen($digits) - 4))).substr($digits, -4);
    }
}
