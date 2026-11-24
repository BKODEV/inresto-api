<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MenuSection;
use App\Models\MenuSectionProduit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MenuSection
 */
class MenuSectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
            'ordre' => $this->ordre,
            'nombre_choix' => $this->nombre_choix,
            'imposee' => $this->estImposee(),
            'produits' => $this->propositions->map(fn (MenuSectionProduit $proposition): array => [
                'produit_id' => $proposition->produit_id,
                'libelle' => $proposition->produit?->libelle,
                'categorie' => $proposition->produit?->categorie?->libelle,
                'statut' => $proposition->produit?->statut->value,
                'supplement' => $proposition->supplement,
                // Sans fiche active, le plat ne déstockerait rien une fois servi.
                'cout_matiere' => $proposition->produit?->fichesTechniques->first()?->cout_matiere,
                'a_fiche_active' => $proposition->produit?->fichesTechniques->isNotEmpty() ?? false,
            ])->values()->all(),
        ];
    }
}
