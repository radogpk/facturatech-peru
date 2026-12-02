<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ruc' => '20'.fake()->unique()->numerify('#########'),
            'razon_social' => fake()->company().' SAC',
            'direccion' => fake()->streetAddress(),
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass_enc' => 'moddatos',
            'sunat_env' => 'beta',
            'is_active' => true,
        ];
    }
}
