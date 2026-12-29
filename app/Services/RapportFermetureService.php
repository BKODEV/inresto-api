<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatutCommandeClient;
use App\Models\Annulation;
use App\Models\CommandeClient;
use App\Models\ImpayeReporte;
use App\Models\Impression;
use App\Models\Paiement;
use App\Models\Remise;
use App\Models\SessionCaisse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Assemble le rapport de fermeture d'une session de caisse — le « ticket Z ».
 *
 * Service de LECTURE : il n'écrit rien et ne fige rien. Les chiffres du
 * rapprochement (théorique, compté, écart) sont déjà gelés en colonnes par
 * {@see SessionCaisseService::fermer()} ; ce qui est recalculé ici est le
 * détail qui les explique, et qui n'a pas à être dupliqué en base.
 *
 * Le rapport répond à trois questions, dans cet ordre :
 *   — qu'a-t-on vendu (le chiffre d'affaires, lu sur les lignes) ;
 *   — que doit contenir le tiroir, et que contient-il (le rapprochement) ;
 *   — quels gestes sensibles ont eu lieu pendant le service.
 */
class RapportFermetureService
{
    /**
     * @return array<string, mixed>
     */
    public function pour(SessionCaisse $session): array
    {
        $session->loadMissing(['caisse.pointDeVente.site', 'user', 'fermePar', 'rapprochements.modePaiement']);

        $tolerance = (float) ($session->caisse?->pointDeVente?->site?->parametreEtablissement
            ?->tolerance_ecart_caisse ?? 0);

        return [
            'session' => $session,
            'tolerance' => $tolerance,
            'ecart_sens' => $session->sensEcart($tolerance),
            'notes_encaissees' => $this->nombreNotesEncaissees($session),
            'chiffre_affaires' => $this->chiffreAffaires($session),
            'ventes_du_service' => $this->ventesDuService($session),
            'paiements_sans_vente' => $this->paiementsSansVente($session),
            'modes' => $this->encaisseParMode($session),
            'rapprochements' => $session->rapprochements()
                ->with('modePaiement')
                ->get()
                ->sortByDesc(fn ($r): bool => (bool) $r->modePaiement?->compte_en_caisse)
                ->values()
                ->all(),
            'total_pourboires' => $session->totalPourboires(),
            // Sorties du tiroir pendant le service : elles expliquent qu'un
            // théorique soit plus bas que la recette encaissée.
            'versements' => $session->versements()
                ->with('user')
                ->orderBy('date_heure')
                ->get()
                ->all(),
            'pourboires_par_serveur' => $session->pourboiresParServeur(),
            // Notes servies non réglées que la fermeture a passées à la
            // session suivante, et celles que cette session a reprises.
            'impayes_reportes' => ImpayeReporte::query()
                ->with(['commande', 'user'])
                ->where('session_caisse_id', $session->id)
                ->orderBy('id')
                ->get()
                ->all(),
            'impayes_repris' => ImpayeReporte::query()
                ->with(['commande', 'session'])
                ->where('session_reprise_id', $session->id)
                ->orderBy('id')
                ->get()
                ->all(),
            // Reçu ici sur des notes reportées ensuite, par note : encaissé
            // aujourd'hui, mais la vente comptera à la session qui la solde.
            'acomptes_reportes' => Paiement::query()
                ->where('session_caisse_id', $session->id)
                ->whereIn('commande_client_id', ImpayeReporte::query()
                    ->where('session_caisse_id', $session->id)
                    ->select('commande_client_id'))
                ->groupBy('commande_client_id')
                ->selectRaw('commande_client_id, SUM(montant) as total')
                ->pluck('total', 'commande_client_id')
                ->map(fn ($total): float => round((float) $total, 2))
                ->all(),
            // Argent entré dans cette caisse pour des notes de sessions PLUS
            // ANCIENNES : il explique un encaissé supérieur au chiffre
            // d'affaires. Un acompte fixé ici, dont la note est partie vers une
            // session suivante, n'en est pas un.
            'impayes_regles' => Paiement::query()
                ->with(['commande', 'modePaiement'])
                ->where('session_caisse_id', $session->id)
                ->whereHas('commande.sessionCaisse', fn ($q) => $q->where('ouvert_le', '<', $session->ouvert_le))
                ->orderBy('id')
                ->get()
                ->all(),
            'gestes' => $this->gestesSensibles($session),
        ];
    }

    private function nombreNotesEncaissees(SessionCaisse $session): int
    {
        return $session->commandes()
            ->where('statut', StatutCommandeClient::Encaissee->value)
            ->count();
    }

    /**
     * Chiffre d'affaires de la session : les LIGNES actives des notes
     * encaissées, jamais les paiements. Un pourboire n'est pas une vente, et un
     * règlement hors tiroir reste du chiffre d'affaires.
     */
    private function chiffreAffaires(SessionCaisse $session): float
    {
        return round((float) DB::table('lignes_commande_client as l')
            ->join('commandes_client as cc', 'cc.id', '=', 'l.commande_client_id')
            ->where('cc.session_caisse_id', $session->id)
            ->where('cc.statut', StatutCommandeClient::Encaissee->value)
            ->where('l.statut', 'actif')
            ->sum(DB::raw('l.quantite * l.prix_unitaire')), 2);
    }

    /**
     * Ce qui a été vendu PENDANT ce service, à côté du chiffre d'affaires qui
     * ne compte que les notes soldées : une note reportée a bien été vendue
     * ici, une note reprise l'avait été dans une session précédente.
     *
     * @return array{reportees: float, reprises: float, total: float}
     */
    private function ventesDuService(SessionCaisse $session): array
    {
        $reprises = ImpayeReporte::query()->where('session_reprise_id', $session->id)->pluck('commande_client_id');
        $reportees = ImpayeReporte::query()->where('session_caisse_id', $session->id)
            ->pluck('commande_client_id')
            ->diff($reprises);

        $vendu = fn (Collection $ids): float => round((float) DB::table('lignes_commande_client')
            ->whereIn('commande_client_id', $ids)
            ->where('statut', 'actif')
            ->sum(DB::raw('quantite * prix_unitaire')), 2);

        $soldeesIci = $session->commandes()
            ->where('statut', StatutCommandeClient::Encaissee->value)
            ->whereKey($reprises)
            ->pluck('id');

        $montantReportees = $vendu($reportees);
        $montantReprises = $vendu($soldeesIci);

        return [
            'reportees' => $montantReportees,
            'reprises' => $montantReprises,
            'total' => round($this->chiffreAffaires($session) + $montantReportees - $montantReprises, 2),
        ];
    }

    /**
     * Argent compté dans cette caisse sans vente soldée en face, note par note :
     * c'est ce qui explique un encaissé supérieur au chiffre d'affaires. Les
     * notes reportées et les impayés anciens ont déjà leur section.
     *
     * @return array<int, array{commande_id: int, raison: string, montant: float}>
     */
    private function paiementsSansVente(SessionCaisse $session): array
    {
        $reportees = ImpayeReporte::query()->where('session_caisse_id', $session->id)->pluck('commande_client_id');

        return Paiement::query()
            ->recusPar($session->id)
            ->whereNotIn('commande_client_id', $reportees)
            ->with('commande.sessionCaisse')
            ->orderBy('id')
            ->get()
            ->groupBy('commande_client_id')
            ->map(function (Collection $paiements, int $id) use ($session): ?array {
                $commande = $paiements->first()->commande;
                $recu = round((float) $paiements->sum(fn (Paiement $p): float => (float) $p->montant), 2);
                $ailleurs = $commande->session_caisse_id !== $session->id;

                if ($ailleurs && $commande->sessionCaisse?->ouvert_le < $session->ouvert_le) {
                    return null;
                }

                [$raison, $montant] = match (true) {
                    $commande->statut === StatutCommandeClient::Annulee => ['note annulée après paiement', $recu],
                    $ailleurs => ['payée d\'avance, servie dans une autre session', $recu],
                    $commande->statut !== StatutCommandeClient::Encaissee => ['payée, pas encore servie ou clôturée', $recu],
                    default => ['trop payé', round($commande->montantPaye() - $commande->montantDu(), 2)],
                };

                return $montant > 0 ? ['commande_id' => $id, 'raison' => $raison, 'montant' => $montant] : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Encaissé par mode, recette et pourboire séparés, en signalant lesquels
     * finissent dans le tiroir compté — c'est la ligne de partage du
     * rapprochement.
     *
     * @return array<int, array{mode: string, compte_en_caisse: bool, montant: float, pourboire: float}>
     */
    private function encaisseParMode(SessionCaisse $session): array
    {
        return Paiement::query()
            ->join('commandes_client as cc', 'cc.id', '=', 'paiements.commande_client_id')
            ->join('modes_de_paiement as mdp', 'mdp.id', '=', 'paiements.mode_de_paiement_id')
            ->recusPar($session->id)
            ->groupBy('mdp.id', 'mdp.libelle', 'mdp.compte_en_caisse', 'mdp.ordre')
            ->orderByDesc('mdp.compte_en_caisse')
            ->orderBy('mdp.ordre')
            ->selectRaw('mdp.libelle as mode, mdp.compte_en_caisse, SUM(paiements.montant) as montant, SUM(paiements.pourboire) as pourboire')
            ->get()
            ->map(fn ($ligne): array => [
                'mode' => (string) $ligne->mode,
                'compte_en_caisse' => (bool) $ligne->compte_en_caisse,
                'montant' => round((float) $ligne->montant, 2),
                'pourboire' => round((float) $ligne->pourboire, 2),
            ])
            ->all();
    }

    /**
     * Les gestes qui déplacent de l'argent sans vendre. Ce sont eux qu'on relit
     * quand un écart interroge : une remise, une annulation ou une note
     * réimprimée sont les trois façons connues de faire sortir de la valeur
     * sans que la caisse le voie.
     *
     * @return array{remises: array{nombre: int, montant: float}, annulations: int, reimpressions: int}
     */
    private function gestesSensibles(SessionCaisse $session): array
    {
        $notes = CommandeClient::query()
            ->where('session_caisse_id', $session->id)
            ->select('id');

        $remises = Remise::query()->whereIn('commande_client_id', $notes->clone())->get();

        return [
            'remises' => [
                'nombre' => $remises->count(),
                // Une remise en pourcentage n'a de montant que rapportée à sa
                // note : on le calcule note par note plutôt que d'additionner
                // des pourcentages, ce qui ne voudrait rien dire.
                'montant' => round($remises->sum(
                    fn (Remise $remise): float => $remise->montantPour(
                        $remise->commande?->montantLignesActives() ?? 0.0
                    )
                ), 2),
            ],
            'annulations' => Annulation::query()
                ->where('annulable_type', (new CommandeClient)->getMorphClass())
                ->whereIn('annulable_id', $notes->clone())
                ->count(),
            'reimpressions' => Impression::query()
                ->where('imprimable_type', (new CommandeClient)->getMorphClass())
                ->whereIn('imprimable_id', $notes->clone())
                ->count(),
        ];
    }
}
