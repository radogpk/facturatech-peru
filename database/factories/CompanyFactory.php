<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Company>
 */
class CompanyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ruc' => '20' . fake()->unique()->numerify('#########'),
            'razon_social' => fake()->company() . ' SAC',
            'direccion' => fake()->streetAddress(),
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass_enc' => 'moddatos',
            'sunat_env' => 'beta',
            'is_active' => true,
        ];
    }
}
