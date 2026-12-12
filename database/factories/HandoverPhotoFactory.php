<?php

namespace Database\Factories;

use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HandoverPhoto>
 */
class HandoverPhotoFactory extends Factory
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
            'stage' => HandoverStage::Pickup,
            'path' => 'handover/'.fake()->uuid().'.jpg',
            'uploaded_by' => null,
        ];
    }
}
