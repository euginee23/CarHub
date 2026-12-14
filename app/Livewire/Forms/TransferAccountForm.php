<?php

namespace App\Livewire\Forms;

use App\Enums\TransferMethod;
use App\Support\TransferAccount;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Livewire\Form;

/**
 * Where CarHub should send money: a rental company's payout account, or the
 * account a renter's refund goes to. GCash and Maya are identified by the
 * mobile number; a bank account by its bank and account number.
 */
class TransferAccountForm extends Form
{
    public string $method = 'gcash';

    public string $account_name = '';

    public string $account_number = '';

    public string $bank_name = '';

    /**
     * Start from an account already on file.
     */
    public function fillFromAccount(?TransferAccount $account): void
    {
        if ($account === null) {
            return;
        }

        $this->method = $account->method->value;
        $this->account_name = $account->accountName;
        $this->account_number = $account->accountNumber;
        $this->bank_name = (string) $account->bankName;
    }

    /**
     * Validate the fields and return them as an account.
     */
    public function toAccount(): TransferAccount
    {
        $this->account_name = trim($this->account_name);
        $this->account_number = preg_replace('/[\s-]+/', '', $this->account_number) ?? '';
        $this->bank_name = trim($this->bank_name);

        $this->validate();

        return new TransferAccount(
            TransferMethod::from($this->method),
            $this->account_name,
            $this->account_number,
            $this->method === TransferMethod::Bank->value ? $this->bank_name : null,
        );
    }

    /**
     * Get the validation rules for an account.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function rules(): array
    {
        $isBank = $this->method === TransferMethod::Bank->value;

        return [
            'method' => ['required', Rule::enum(TransferMethod::class)],
            'account_name' => ['required', 'string', 'min:3', 'max:100'],
            'account_number' => $isBank
                ? ['required', 'string', 'regex:/^\d{6,20}$/']
                : ['required', 'string', 'regex:/^(\+639|09)\d{9}$/'],
            'bank_name' => [$isBank ? 'required' : 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'account_number.regex' => $this->method === TransferMethod::Bank->value
                ? __('Enter the account number using digits only.')
                : __('Enter the mobile number registered to the account, e.g. 09171234567.'),
            'bank_name.required' => __('Enter the name of the bank, e.g. BDO or BPI.'),
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'method' => __('how to receive the money'),
            'account_name' => __('account name'),
            'account_number' => __('account number'),
            'bank_name' => __('bank'),
        ];
    }
}
