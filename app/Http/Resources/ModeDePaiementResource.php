<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ModeDePaiementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'libelle' => $this->libelle,
            /** Cet argent finit-il dans le tiroir qu'on compte à la fermeture ? */
            'compte_en_caisse' => $this->compte_en_caisse,
            /** Le paiement par ce mode exige-t-il l'appartement du client ? */
            'exige_appartement' => $this->exige_appartement,
            'ordre' => $this->ordre,
            'statut' => $this->statut->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
