<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CorrectionVenteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'motif' => $this->motif,
            'auteur' => $this->whenLoaded('user', fn (): string => trim($this->user->prenom.' '.$this->user->nom)),
            'avant' => $this->avant,
            'apres' => $this->apres,
            'stock_ajuste' => $this->stock_ajuste,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
