<?php

namespace App\Livewire\Forms;

use App\Enums\FuelType;
use App\Enums\Transmission;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Vehicle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Form;

class VehicleForm extends Form
{
    public string $brand = '';

    public string $model = '';

    public string $year = '';

    public string $plate_number = '';

    public string $registration_expires_on = '';

    /**
     * A new scan or photo of the OR/CR.
     */
    public ?TemporaryUploadedFile $registration = null;

    /**
     * Whether an OR/CR must come with this save: there is none on file that still
     * counts, or the plate number changed.
     */
    public bool $registrationRequired = true;

    /**
     * The listing being edited, so its own plate number is not a duplicate.
     */
    public ?int $vehicleId = null;

    public string $type = '';

    public string $transmission = 'Automatic';

    public string $fuel = 'Gasoline';

    public string $seats = '5';

    public string $price_per_day = '';

    public string $description = '';

    /** @var array<int, string> */
    public array $features = [];

    public string $location = '';

    public ?float $latitude = null;

    public ?float $longitude = null;

    public string $status = 'draft';

    public bool $instant_book = false;

    /**
     * Whether renters may only take the vehicle so far without paying more.
     */
    public bool $limits_travel = false;

    public string $travel_radius_km = '';

    public string $out_of_area_rate_per_km = '';

    /**
     * Populate the form from an existing listing.
     */
    public function fillFromVehicle(Vehicle $vehicle): void
    {
        $this->brand = $vehicle->brand;
        $this->model = $vehicle->model;
        $this->year = (string) $vehicle->year;
        $this->plate_number = (string) $vehicle->plate_number;
        $this->registration_expires_on = (string) $vehicle->registration_expires_on?->toDateString();
        $this->vehicleId = $vehicle->id;
        $this->type = $vehicle->type->value;
        $this->transmission = $vehicle->transmission->value;
        $this->fuel = $vehicle->fuel->value;
        $this->seats = (string) $vehicle->seats;
        $this->price_per_day = (string) $vehicle->price_per_day;
        $this->description = $vehicle->description;
        $this->features = $vehicle->features;
        $this->location = $vehicle->location;
        $this->latitude = $vehicle->latitude;
        $this->longitude = $vehicle->longitude;
        $this->status = $vehicle->status->value;
        $this->instant_book = $vehicle->instant_book;
        $this->limits_travel = $vehicle->hasTravelLimit();
        $this->travel_radius_km = (string) $vehicle->travel_radius_km;
        $this->out_of_area_rate_per_km = $vehicle->hasTravelLimit() ? (string) $vehicle->out_of_area_rate_per_km : '';
    }

    /**
     * The travel area settings as the vehicle stores them: no limit clears both.
     *
     * @return array{travel_radius_km: int|null, out_of_area_rate_per_km: int}
     */
    public function travelArea(): array
    {
        return $this->limits_travel
            ? ['travel_radius_km' => (int) $this->travel_radius_km, 'out_of_area_rate_per_km' => (int) $this->out_of_area_rate_per_km]
            : ['travel_radius_km' => null, 'out_of_area_rate_per_km' => 0];
    }

    /**
     * Get the validation rules for a vehicle listing.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function rules(): array
    {
        return [
            'brand' => ['required', 'string', 'max:50'],
            'model' => ['required', 'string', 'max:50'],
            'year' => ['required', 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'plate_number' => ['required', 'string', 'regex:'.Vehicle::PLATE_PATTERN, Rule::unique('vehicles', 'plate_number')->ignore($this->vehicleId)],
            'registration_expires_on' => ['required', 'date', 'after_or_equal:today'],
            'registration' => [$this->registrationRequired ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'type' => ['required', Rule::enum(VehicleType::class)],
            'transmission' => ['required', Rule::enum(Transmission::class)],
            'fuel' => ['required', Rule::enum(FuelType::class)],
            'seats' => ['required', 'integer', 'min:2', 'max:30'],
            'price_per_day' => ['required', 'integer', 'min:500', 'max:100000'],
            'description' => ['required', 'string', 'min:30', 'max:2000'],
            'features' => ['array'],
            'features.*' => ['string', 'max:50'],
            'location' => ['required', 'string', 'max:100'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'status' => ['required', Rule::enum(VehicleStatus::class)],
            'instant_book' => ['boolean'],
            'limits_travel' => ['boolean'],
            'travel_radius_km' => ['exclude_unless:limits_travel,true', 'required', 'integer', 'min:5', 'max:1000'],
            'out_of_area_rate_per_km' => ['exclude_unless:limits_travel,true', 'required', 'integer', 'min:1', 'max:500'],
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
            'latitude.required' => __('Drop a pin on the map to set the pickup point.'),
            'plate_number.regex' => __('Enter the plate as printed, e.g. ABC 1234.'),
            'plate_number.unique' => __('Another listing already has this plate number.'),
            'registration_expires_on.after_or_equal' => __('This registration has expired. Renew it with the LTO before listing the vehicle.'),
            'registration.required' => __('Upload a clear photo or scan of the OR/CR.'),
            'travel_radius_km.required' => __('Set how far renters may go for free.'),
            'out_of_area_rate_per_km.required' => __('Set what each extra kilometre costs.'),
        ];
    }
}
