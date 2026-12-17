<?php

namespace App\Livewire\Forms;

use App\Models\TrackerRequest;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Livewire\Form;

/**
 * A rental company's request for GPS trackers: who and where it is (the
 * company name and complete address), how many, which vehicles they are for,
 * and anything else CarHub should know.
 */
class TrackerRequestForm extends Form
{
    public string $company_name = '';

    public string $company_address = '';

    public int $quantity = 1;

    /**
     * @var array<int, string>
     */
    public array $vehicle_ids = [];

    public string $note = '';

    /**
     * Start from the company name and address on the company's account.
     */
    public function fillFromCompany(User $company): void
    {
        $this->company_name = (string) ($company->company_name ?: $company->name);
        $this->company_address = (string) $company->company_address;
    }

    /**
     * Ask for at least one tracker per vehicle chosen.
     */
    public function matchQuantityToVehicles(): void
    {
        $this->quantity = max($this->quantity, count($this->vehicle_ids), 1);
    }

    /**
     * The validation rules for the form.
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:120'],
            'company_address' => ['required', 'string', 'min:10', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.TrackerRequest::MAX_QUANTITY],
            'vehicle_ids' => ['array'],
            'vehicle_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * The names used in validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'company_name' => __('company name'),
            'company_address' => __('complete company address'),
            'quantity' => __('number of trackers'),
            'vehicle_ids' => __('vehicles'),
            'note' => __('note'),
        ];
    }
}
