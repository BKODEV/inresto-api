<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuSection;
use App\Models\Produit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MenuSection>
 */
class MenuSectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'produit_id' => Produit::factory()->menu(),
            'libelle' => fake()->randomElement(['Entrée', 'Plat', 'Dessert']),
            'ordre' => 1,
            'nombre_choix' => 1,
        ];
    }
}
