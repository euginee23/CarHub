<?php

namespace Database\Factories;

use App\Models\CompanyContract;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyContract>
 */
class CompanyContractFactory extends Factory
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
            'path' => fn (array $attributes) => 'company-contracts/'.$attributes['company_id'].'/'.fake()->uuid().'.pdf',
            'original_name' => 'Rental agreement.pdf',
            'mime_type' => 'application/pdf',
            'size' => fake()->numberBetween(50_000, 900_000),
        ];
    }

    /**
     * Indicate that the company replaced or removed the contract.
     */
    public function retired(): static
    {
        return $this->state(fn (array $attributes) => [
            'retired_at' => now(),
        ]);
    }
}
