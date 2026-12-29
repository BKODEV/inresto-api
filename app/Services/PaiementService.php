<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatutCommandeClient;
use App\Exceptions\PaiementException;
use App\Exceptions\SessionCaisseException;
use App\Models\CommandeClient;
use App\Models\Paiement;

/**
 * Enregistre les paiements d'une commande. Plusieurs paiements (fractionnement)
 * sont possibles, le surpaiement est autorisé. Un paiement n'est accepté que sur
 * une commande SERVIE, jamais sur une commande encaissée (immuable).
 *
 * En saisie différée, le paiement qui solde la note l'encaisse aussi : le
 * repas est passé, il n'y a rien à attendre entre le règlement et la clôture.
 *
 * Seule exception à « servie d'abord » : le PRÉPAIEMENT de la vente rapide,
 * sur une note déjà partie en cuisine. Elle s'encaisse d'elle-même une fois
 * servie (voir CommandeClientService::servir()).
 */
class PaiementService
{
    public function __construct(private readonly CommandeClientService $commandes) {}

    /**
     * @param  array{mode_de_paiement_id: int, montant: float|string, pourboire?: float|string|null, montant_recu?: float|string|null, reference_externe?: string|null, appartement?: string|null}  $data
     *
     * @throws PaiementException
     */
    public function ajouter(CommandeClient $commande, array $data, string $userId, bool $prepaiement = false): Paiement
    {
        if ($commande->estEncaissee()) {
            throw PaiementException::commandeImmuable($commande->id);
        }

        $prepayable = $prepaiement && $commande->statut === StatutCommandeClient::EnvoyeeEnCuisine;

        if (! $commande->estServie() && ! $prepayable) {
            throw PaiementException::commandeNonServie($commande->id);
        }

        // Une note reportée attend dans sa caisse fermée que la session
        // suivante la reprenne : l'encaisser avant ferait entrer l'argent dans
        // un tiroir déjà compté.
        if ($commande->sessionCaisse !== null && ! $commande->sessionCaisse->estOuverte()) {
            throw SessionCaisseException::sessionFermeeSansReprise($commande->id);
        }

        // Saisi au moment de régler par l'hébergement : la note le garde, pour
        // l'addition, le reçu et le rapprochement avec la réception.
        $appartement = trim((string) ($data['appartement'] ?? ''));
        if ($appartement !== '') {
            $commande->appartement_nom = $appartement;
            $commande->save();
        }

        $paiement = $commande->paiements()->make([
            'mode_de_paiement_id' => $data['mode_de_paiement_id'],
            'montant' => $data['montant'],
            'pourboire' => $data['pourboire'] ?? 0,
            'montant_recu' => $data['montant_recu'] ?? null,
            'reference_externe' => $data['reference_externe'] ?? null,
        ]);
        $paiement->user_id = $userId;
        $paiement->date_heure = now();
        $paiement->save();

        $commande->refresh();
        if ($commande->estEnSaisieDifferee() && $commande->resteAPayer() <= 0) {
            $this->commandes->encaisser($commande, $userId);
        }

        return $paiement->load('modePaiement');
    }
}
