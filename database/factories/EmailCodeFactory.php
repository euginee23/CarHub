<?php

namespace Database\Factories;

use App\Enums\EmailCodePurpose;
use App\Models\EmailCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailCode>
 */
class EmailCodeFactory extends Factory
{
    /**
     * Define the model's default state. The plain code is always 123456.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'purpose' => EmailCodePurpose::Verify,
            'code_hash' => EmailCode::hash('123456'),
            'expires_at' => now()->addMinutes(10),
        ];
    }

    /**
     * Indicate that the code is for logging in on a new device.
     */
    public function forLogin(): static
    {
        return $this->state(fn (array $attributes) => [
            'purpose' => EmailCodePurpose::Login,
        ]);
    }
}
