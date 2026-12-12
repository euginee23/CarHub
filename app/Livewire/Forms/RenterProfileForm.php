<?php

namespace App\Livewire\Forms;

use App\Concerns\ContactValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Livewire\Form;

/**
 * The details a renter fills in before renting: how to reach them, where they
 * live, that they are an adult, and who to call if something happens on a trip.
 */
class RenterProfileForm extends Form
{
    use ContactValidationRules;

    public string $phone = '';

    public string $address = '';

    public string $birthdate = '';

    public string $emergency_contact_name = '';

    public string $emergency_contact_phone = '';

    public string $emergency_contact_relationship = '';

    /**
     * Start from what the renter already has on file.
     */
    public function fillFromUser(User $user): void
    {
        $this->phone = (string) $user->phone;
        $this->address = (string) $user->address;
        $this->birthdate = (string) $user->birthdate?->toDateString();
        $this->emergency_contact_name = (string) $user->emergency_contact_name;
        $this->emergency_contact_phone = (string) $user->emergency_contact_phone;
        $this->emergency_contact_relationship = (string) $user->emergency_contact_relationship;
    }

    /**
     * Get the validation rules for a renter's profile.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function rules(): array
    {
        return [
            'phone' => $this->phoneRules(),
            'address' => ['required', 'string', 'min:10', 'max:255'],
            'birthdate' => ['required', ...array_slice($this->birthdateRules(), 1)],
            'emergency_contact_name' => ['required', 'string', 'min:3', 'max:255'],
            'emergency_contact_phone' => [...$this->phoneRules(), 'different:phone'],
            'emergency_contact_relationship' => ['required', 'string', 'max:50'],
        ];
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'phone.regex' => __('Enter a Philippine mobile number, e.g. 09171234567.'),
            'emergency_contact_phone.regex' => __('Enter a Philippine mobile number, e.g. 09171234567.'),
            'emergency_contact_phone.different' => __('Use someone else\'s number, not your own.'),
            'birthdate.before_or_equal' => __('You must be at least 18 years old to rent.'),
            'address.min' => __('Enter your full address: street, barangay, and city.'),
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
            'phone' => __('mobile number'),
            'emergency_contact_name' => __('emergency contact\'s name'),
            'emergency_contact_phone' => __('emergency contact\'s number'),
            'emergency_contact_relationship' => __('relationship'),
        ];
    }
}
