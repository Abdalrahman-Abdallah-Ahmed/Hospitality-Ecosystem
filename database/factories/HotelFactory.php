<?php

namespace Database\Factories;

use App\Models\Hotel;
use App\Models\HotelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

class HotelFactory extends Factory
{
    protected $model = Hotel::class;

    public function definition(): array
    {
        return [
            'hotel_group_id' => HotelGroup::factory(),
            'name' => $this->faker->company().' Hotel',
            'slug' => $this->faker->unique()->slug(),
            'timezone' => 'UTC',
            'currency' => 'USD',
            'country_code' => 'US',
            'city' => $this->faker->city(),
            'address' => $this->faker->address(),
            // Full numbers: a hotel's phones are saved with their country code (spec 047).
            'whatsapp_number' => $this->faker->numerify('+2010########'),
            'email' => $this->faker->unique()->companyEmail(),
            'phone' => $this->faker->numerify('+2010########'),
            'settings' => [],
            'is_active' => true,
        ];
    }
}
