<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuSection;
use App\Models\MenuSectionProduit;
use App\Models\Produit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MenuSectionProduit>
 */
class MenuSectionProduitFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'menu_section_id' => MenuSection::factory(),
            'produit_id' => Produit::factory(),
            'supplement' => 0,
            'ordre' => 1,
        ];
    }
}
