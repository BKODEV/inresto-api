<?php

namespace App\Http\Requests\SessionCaisse;

use App\Models\CommandeClient;
use App\Models\Paiement;
use App\Models\SessionCaisse;

/**
 * Une vente rapide en plein service : mêmes champs que la saisie rapide d'un
 * rattrapage, mais ouverte à qui prend les commandes ET encaisse, sur une
 * session de son périmètre.
 */
class VenteRapideRequest extends SaisirNoteDiffereeRequest
{
    public function authorize(): bool
    {
        /** @var SessionCaisse $session */
        $session = $this->route('session');
        $user = $this->user();

        return $user->can('create', CommandeClient::class)
            && $user->can('create', Paiement::class)
            && $user->appartientAuSite($session->siteId());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Le billet tendu, pour la monnaie : facultatif, l'appoint par défaut.
            'paiements.*.montant_recu' => ['nullable', 'numeric', 'gt:0'],
        ];
    }
}
