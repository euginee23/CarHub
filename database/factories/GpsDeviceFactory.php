<?php

namespace Database\Factories;

use App\Models\GpsDevice;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GpsDevice>
 */
class GpsDeviceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'vehicle_id' => Vehicle::factory(),
            'company_id' => fn (array $attributes) => $attributes['vehicle_id'] === null ? null : Vehicle::whereKey($attributes['vehicle_id'])->value('company_id'),
            'label' => 'ESP32 tracker',
            'token_hash' => GpsDevice::hashToken(GpsDevice::newToken()),
        ];
    }

    /**
     * A hardware tracker that enrolled itself and has not been given to anyone yet.
     */
    public function enrolled(?string $imei = null): static
    {
        return $this->state(fn (array $attributes) => [
            'vehicle_id' => null,
            'company_id' => null,
            'label' => null,
            'imei' => $imei ?? fake()->unique()->numerify('86#############'),
            'model' => 'A7670G',
            'firmware' => '1.0.0',
        ]);
    }

    /**
     * Given to a rental company, without being fitted to a vehicle.
     */
    public function forCompany(User $company): static
    {
        return $this->state(fn (array $attributes) => [
            'company_id' => $company->id,
        ]);
    }

    /**
     * Reporting right now with a GPS fix at the given position.
     */
    public function reporting(float $lat = 10.3157, float $lng = 123.8854): static
    {
        return $this->state(fn (array $attributes) => [
            'last_seen_at' => now(),
            'last_fix_at' => now(),
            'last_latitude' => $lat,
            'last_longitude' => $lng,
            'gps_fix' => true,
            'satellites' => 9,
            'hdop' => 0.9,
            'battery_percent' => 76,
            'signal_dbm' => -73,
            'network' => 'SMART LTE',
        ]);
    }

    /**
     * Use a known plain-text token, so tests can authenticate as the device.
     */
    public function withToken(string $token): static
    {
        return $this->state(fn (array $attributes) => [
            'token_hash' => GpsDevice::hashToken($token),
        ]);
    }
}
