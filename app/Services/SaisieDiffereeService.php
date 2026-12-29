<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SessionCaisseException;
use App\Http\Middleware\HorlogeSaisieDifferee;
use App\Models\CommandeClient;
use App\Models\ModeDePaiement;
use App\Models\SessionCaisse;
use Illuminate\Support\Facades\DB;

/**
 * Saisie rapide d'une note dans une session de rattrapage : la note est
 * ouverte, ses plats validés (servis, déstockés), réglée et encaissée en une
 * seule fois — tout ou rien.
 *
 * Aucune règle propre : chaque étape passe par le service qui la gouverne
 * d'ordinaire, et l'horloge de la requête est déjà remontée à l'ouverture de
 * la session (voir {@see HorlogeSaisieDifferee}).
 */
class SaisieDiffereeService
{
    public function __construct(
        private readonly CommandeClientService $commandes,
        private readonly PaiementService $paiements,
    ) {}

    /**
     * @param  array{table_id: int, notes?: string|null, lignes: array<int, array<string, mixed>>, paiements: array<int, array{mode_de_paiement_id: int, montant: float|string, appartement?: string|null}>}  $data
     *
     * @throws SessionCaisseException
     */
    public function saisirNote(SessionCaisse $session, array $data, string $userId): CommandeClient
    {
        if (! $session->estSaisieDifferee() || ! $session->estOuverte()) {
            throw SessionCaisseException::pasUneSaisieDiffereeOuverte($session->id);
        }

        return DB::transaction(function () use ($session, $data, $userId): CommandeClient {
            $commande = $this->commandes->creer([
                'table_id' => $data['table_id'],
                'session_caisse_id' => $session->id,
                'notes' => $data['notes'] ?? null,
            ], $userId);

            $commande = $this->commandes->envoyerEnCuisine($commande, $data['lignes'], $userId);

            $du = $commande->fresh()->montantDu();
            $regle = round((float) collect($data['paiements'])->sum(fn (array $p): float => (float) $p['montant']), 2);

            if (abs($du - $regle) > 0.009) {
                throw SessionCaisseException::reglementDifferent($du, $regle);
            }

            foreach ($data['paiements'] as $paiement) {
                $mode = ModeDePaiement::query()->findOrFail($paiement['mode_de_paiement_id']);

                $this->paiements->ajouter($commande->fresh(), [
                    'mode_de_paiement_id' => $mode->id,
                    'montant' => $paiement['montant'],
                    // Le cahier ne dit pas quel billet a été tendu : l'appoint
                    // est réputé juste.
                    'montant_recu' => $mode->compte_en_caisse ? $paiement['montant'] : null,
                    'appartement' => $paiement['appartement'] ?? null,
                ], $userId);
            }

            // Le paiement qui solde une note différée l'encaisse déjà (voir
            // PaiementService) : on ne clôt que ce qui ne l'est pas encore.
            $commande = $commande->fresh();

            return $commande->estEncaissee()
                ? $commande->load(['table', 'sessionCaisse', 'lignes.produit'])
                : $this->commandes->encaisser($commande, $userId);
        });
    }

    /**
     * Vente rapide en plein service : la note est ouverte, envoyée en cuisine
     * (bons émis comme d'ordinaire) et réglée d'avance, tout ou rien. Elle
     * reste en cuisine et s'encaisse d'elle-même une fois servie.
     *
     * @param  array{table_id: int, notes?: string|null, lignes: array<int, array<string, mixed>>, paiements: array<int, array{mode_de_paiement_id: int, montant: float|string, appartement?: string|null, montant_recu?: float|string|null}>}  $data
     *
     * @throws SessionCaisseException
     */
    public function venteRapide(SessionCaisse $session, array $data, string $userId): CommandeClient
    {
        if ($session->estSaisieDifferee() || ! $session->estOuverte()) {
            throw SessionCaisseException::venteRapideImpossible($session->id);
        }

        return DB::transaction(function () use ($session, $data, $userId): CommandeClient {
            $commande = $this->commandes->creer([
                'table_id' => $data['table_id'],
                'session_caisse_id' => $session->id,
                'notes' => $data['notes'] ?? null,
            ], $userId);

            $commande = $this->commandes->envoyerEnCuisine($commande, $data['lignes'], $userId);

            $du = $commande->fresh()->montantDu();
            $regle = round((float) collect($data['paiements'])->sum(fn (array $p): float => (float) $p['montant']), 2);

            if (abs($du - $regle) > 0.009) {
                throw SessionCaisseException::reglementDifferent($du, $regle);
            }

            foreach ($data['paiements'] as $paiement) {
                $mode = ModeDePaiement::query()->findOrFail($paiement['mode_de_paiement_id']);

                $this->paiements->ajouter($commande->fresh(), [
                    'mode_de_paiement_id' => $mode->id,
                    'montant' => $paiement['montant'],
                    'montant_recu' => $mode->compte_en_caisse
                        ? ($paiement['montant_recu'] ?? $paiement['montant'])
                        : null,
                    'appartement' => $paiement['appartement'] ?? null,
                ], $userId, prepaiement: true);
            }

            return $commande->fresh()->load(['table', 'sessionCaisse', 'lignes.produit', 'paiements.modePaiement']);
        });
    }
}
