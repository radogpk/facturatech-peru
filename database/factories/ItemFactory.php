<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Item>
 */
class ItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'type' => 'product',
            'code' => strtoupper(fake()->unique()->bothify('ITM-####')),
            'name' => fake()->words(3, true),
            'unit_code' => 'NIU',
            'price_pen' => 100.00,
            'igv_type' => '10',
            'is_detraction_eligible' => false,
            'detraction_code' => null,
            'is_active' => true,
        ];
    }
}
