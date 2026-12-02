<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'doc_type' => '6',
            'doc_number' => '20'.fake()->unique()->numerify('#########'),
            'name' => fake()->company(),
            'address' => fake()->address(),
            'phone' => '9'.fake()->numerify('########'),
            'email' => fake()->safeEmail(),
        ];
    }
}
