<?php

namespace App\Livewire\Forms;

use App\Models\TrackerRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Livewire\Form;

/**
 * A rental company's request for GPS trackers: how many, which vehicles they
 * are for, and anything CarHub should know, such as where to deliver them.
 */
class TrackerRequestForm extends Form
{
    public int $quantity = 1;

    /**
     * @var array<int, string>
     */
    public array $vehicle_ids = [];

    public string $note = '';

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
            'quantity' => __('number of trackers'),
            'vehicle_ids' => __('vehicles'),
            'note' => __('note'),
        ];
    }
}
