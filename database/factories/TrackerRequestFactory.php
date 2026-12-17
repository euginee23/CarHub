<?php

namespace Database\Factories;

use App\Enums\TrackerRequestStatus;
use App\Models\TrackerRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrackerRequest>
 */
class TrackerRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => User::factory()->verifiedCompany(),
            'company_name' => fake()->company(),
            'company_address' => fake()->streetAddress().', Cebu City, Cebu 6000',
            'quantity' => fake()->numberBetween(1, 3),
            'vehicle_ids' => null,
            'note' => fake()->optional()->sentence(),
            'status' => TrackerRequestStatus::Pending,
        ];
    }

    /**
     * An administrator approved the request.
     */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TrackerRequestStatus::Approved,
            'answer_note' => fake()->sentence(),
            'answered_by' => User::factory()->admin(),
            'answered_at' => now(),
        ]);
    }
}
