<?php

namespace Database\Factories;

use App\Enums\SafetyAlertKind;
use App\Models\Booking;
use App\Models\SafetyAlert;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SafetyAlert>
 */
class SafetyAlertFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'user_id' => fn (array $attributes) => Booking::find($attributes['booking_id'])->renter_id ?? User::factory(),
            'kind' => SafetyAlertKind::Breakdown,
            'message' => fake()->sentence(),
            'latitude' => fake()->latitude(10.25, 10.40),
            'longitude' => fake()->longitude(123.80, 123.95),
            'location_source' => SafetyAlert::SOURCE_PHONE,
        ];
    }

    /**
     * Indicate that someone already handled the alert.
     */
    public function resolved(): static
    {
        return $this->state(fn (array $attributes) => [
            'resolved_at' => now(),
        ]);
    }
}
