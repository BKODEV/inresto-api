<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Statut;
use App\Enums\StatutCommandeClient;
use App\Enums\StatutInventaire;
use App\Enums\StatutSessionCaisse;
use App\Exceptions\CorrectionVenteException;
use App\Models\Annulation;
use App\Models\CommandeClient;
use App\Models\CorrectionVente;
use App\Models\Inventaire;
use App\Models\LigneCommandeClient;
use App\Models\Paiement;
use App\Models\Produit;
use App\Models\SessionCaisse;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Réécrit une vente passée — lignes, prix, règlements — ou l'annule, même dans
 * une caisse fermée, et encaisse plus tard les impayés restés à leur jour.
 *
 * - Chaque correction garde l'état complet avant et après, avec son motif.
 * - Une ligne dont la quantité ou le produit change est remplacée : l'ancienne
 *   devient inactive et rend son stock, la nouvelle déstocke. Les mouvements
 *   sont datés de la vente. Rien ne bouge si un inventaire clôturé depuis a
 *   déjà recalé le stock.
 * - Les sessions fermées touchées voient leur attendu et leur écart refaits,
 *   jamais leur compté.
 */
class CorrectionVenteService
{
    public function __construct(
        private readonly CommandeClientService $commandes,
        private readonly AnnulationService $annulations,
        private readonly SessionCaisseService $sessions,
    ) {}

    /**
     * Remplace le contenu de la note par l'état voulu : ce qui n'est pas dans
     * `lignes` ou `paiements` en est retiré. Le statut suit : soldée, la note
     * est encaissée ; sinon elle devient un impayé.
     *
     * @param  array{motif: string, appartement?: string|null, lignes: list<array{id?: int|null, produit_id: int, quantite: int, prix_unitaire: float|string}>, paiements: list<array{id?: int|null, mode_de_paiement_id: int, montant: float|string}>}  $data
     *
     * @throws CorrectionVenteException
     */
    public function corriger(CommandeClient $commande, array $data, string $userId): CorrectionVente
    {
        return $this->tracer($commande, CorrectionVente::CORRECTION, $data['motif'], $userId, function (CommandeClient $commande, CorrectionVente $trace) use ($data, $userId): void {
            if (array_key_exists('appartement', $data)) {
                $appartement = trim((string) $data['appartement']);
                $commande->appartement_nom = $appartement === '' ? null : $appartement;
            }

            $this->appliquerLignes($commande, $data['lignes'], $trace, $userId);
            $this->appliquerPaiements($commande, $data['paiements'], $userId);

            $commande->montant_total = round($commande->montantLignesActives(), 2);

            $du = $commande->montantDu();
            $paye = $commande->montantPaye();

            if ($paye > $du + 0.009) {
                throw CorrectionVenteException::trop($du, $paye);
            }

            $this->alignerStatut($commande, $userId);
        });
    }

    /**
     * Annule la vente entière : lignes retirées, stock rendu, paiements effacés
     * de la caisse (ils restent dans la trace).
     *
     * @throws CorrectionVenteException
     */
    public function annuler(CommandeClient $commande, string $motif, string $userId): CorrectionVente
    {
        return $this->tracer($commande, CorrectionVente::ANNULATION, $motif, $userId, function (CommandeClient $commande, CorrectionVente $trace) use ($motif, $userId): void {
            foreach ($this->lignesDeTete($commande) as $ligne) {
                $this->retirer($commande, $ligne, $trace, $userId);
            }

            $commande->paiements()->delete();
            $commande->statut = StatutCommandeClient::Annulee;
            $commande->montant_total = 0;
            $commande->encaisse_par = null;
            $commande->encaisse_le = null;
            $commande->save();

            // Présente aussi dans la liste des annulations, comme les autres.
            $commande->morphMany(Annulation::class, 'annulable')->create(['user_id' => $userId, 'motif' => $motif]);
        });
    }

    /**
     * Encaisse tout ou partie d'un impayé resté dans une session fermée. La
     * vente reste à son jour ; l'argent entre dans la session indiquée, par
     * défaut l'unique session ouverte du point de vente.
     *
     * @param  array{mode_de_paiement_id: int, montant: float|string, pourboire?: float|string|null, montant_recu?: float|string|null, reference_externe?: string|null, appartement?: string|null, session_caisse_id?: int|null}  $data
     *
     * @throws CorrectionVenteException
     */
    public function reglerImpaye(CommandeClient $commande, array $data, string $userId): Paiement
    {
        return DB::transaction(function () use ($commande, $data, $userId): Paiement {
            $commande = CommandeClient::query()->lockForUpdate()->findOrFail($commande->id);

            if (! $commande->estImpayeDeSessionFermee()) {
                throw CorrectionVenteException::pasUnImpaye($commande->id);
            }

            $reste = $commande->resteAPayer();

            if ((float) $data['montant'] > $reste + 0.009) {
                throw CorrectionVenteException::montantSuperieurAuReste($reste);
            }

            $session = $this->sessionDeReglement($commande, $data['session_caisse_id'] ?? null);

            $appartement = trim((string) ($data['appartement'] ?? ''));

            if ($appartement !== '') {
                $commande->appartement_nom = $appartement;
            }

            $paiement = $commande->paiements()->make([
                'session_caisse_id' => $session->id,
                'mode_de_paiement_id' => $data['mode_de_paiement_id'],
                'montant' => $data['montant'],
                'pourboire' => $data['pourboire'] ?? 0,
                'montant_recu' => $data['montant_recu'] ?? null,
                'reference_externe' => $data['reference_externe'] ?? null,
            ]);
            $paiement->user_id = $userId;
            $paiement->date_heure = $session->estOuverte() ? now() : $session->ouvert_le;
            $paiement->save();

            $this->alignerStatut($commande, $userId, $paiement->date_heure);
            $this->sessions->recalculerFermeture($session);

            return $paiement->load('modePaiement');
        });
    }

    /**
     * Ce qu'il faut vérifier à la main après la correction.
     *
     * @return list<string>
     */
    public function avertissements(CorrectionVente $correction): array
    {
        $messages = [];

        if (! $correction->stock_ajuste) {
            $messages[] = 'Le stock n\'a pas bougé : un inventaire clôturé depuis cette vente l\'a déjà recalé.';
        }

        $sessionIds = collect([$correction->avant, $correction->apres])
            ->flatMap(fn (?array $etat): array => array_column($etat['sessions'] ?? [], 'id'))
            ->unique();

        foreach (SessionCaisse::query()->whereIn('id', $sessionIds)->get() as $session) {
            if (! $session->estOuverte() && $session->versements()->exists()) {
                $messages[] = "De l'argent de la session #{$session->id} a déjà été versé : vérifiez que le versement reste juste.";
            }
        }

        return $messages;
    }

    /**
     * @param  Closure(CommandeClient, CorrectionVente): void  $geste
     *
     * @throws CorrectionVenteException
     */
    private function tracer(CommandeClient $commande, string $type, string $motif, string $userId, Closure $geste): CorrectionVente
    {
        return DB::transaction(function () use ($commande, $type, $motif, $userId, $geste): CorrectionVente {
            $commande = CommandeClient::query()->with('table.pointDeVente')->lockForUpdate()->findOrFail($commande->id);

            if (! $commande->estServie() && ! $commande->estEncaissee()) {
                throw CorrectionVenteException::noteNonCorrigeable($commande->id);
            }

            $sessionIds = $this->sessionsTouchees($commande);
            $avant = $this->etat($commande, $sessionIds);

            $trace = CorrectionVente::query()->create([
                'commande_client_id' => $commande->id,
                'user_id' => $userId,
                'type' => $type,
                'motif' => $motif,
                'avant' => $avant,
                'stock_ajuste' => ! $this->inventaireDepuis($commande),
            ]);

            $geste($commande, $trace);

            foreach (SessionCaisse::query()->whereIn('id', $sessionIds)->get() as $session) {
                $this->sessions->recalculerFermeture($session);
            }

            $apres = $this->etat($commande->fresh(), $sessionIds);

            if ($apres === $avant) {
                throw CorrectionVenteException::rienAChanger();
            }

            $trace->apres = $apres;
            $trace->save();

            return $trace;
        });
    }

    /**
     * @param  list<array{id?: int|null, produit_id: int, quantite: int, prix_unitaire: float|string}>  $voulues
     *
     * @throws CorrectionVenteException
     */
    private function appliquerLignes(CommandeClient $commande, array $voulues, CorrectionVente $trace, string $userId): void
    {
        $actuelles = $this->lignesDeTete($commande)->keyBy('id');
        $gardees = [];

        foreach ($voulues as $voulue) {
            $id = $voulue['id'] ?? null;
            $actuelle = $id === null ? null : $actuelles->get((int) $id);

            if ($id !== null && ($actuelle === null || in_array((int) $id, $gardees, true))) {
                throw CorrectionVenteException::ligneInconnue((int) $id);
            }

            if ($actuelle !== null) {
                $gardees[] = $actuelle->id;
            }

            $memeArticle = $actuelle !== null
                && $actuelle->produit_id === (int) $voulue['produit_id']
                && $actuelle->quantite === (int) $voulue['quantite'];

            if ($memeArticle) {
                $actuelle->prix_unitaire = $voulue['prix_unitaire'];
                $actuelle->save();

                continue;
            }

            $this->ajouter($commande, $voulue, $actuelle, $trace, $userId);

            if ($actuelle !== null) {
                $this->retirer($commande, $actuelle, $trace, $userId);
            }
        }

        foreach ($actuelles->except($gardees) as $ligne) {
            $this->retirer($commande, $ligne, $trace, $userId);
        }
    }

    /**
     * @param  array{produit_id: int, quantite: int, prix_unitaire: float|string}  $voulue
     * @param  LigneCommandeClient|null  $remplacee  Pour un menu, ses plats sont repris.
     *
     * @throws CorrectionVenteException
     */
    private function ajouter(CommandeClient $commande, array $voulue, ?LigneCommandeClient $remplacee, CorrectionVente $trace, string $userId): void
    {
        $produitId = (int) $voulue['produit_id'];
        $quantite = (int) $voulue['quantite'];
        $menuRepris = $remplacee !== null && $remplacee->est_menu && $remplacee->produit_id === $produitId;

        if (! $menuRepris && Produit::query()->findOrFail($produitId)->est_menu) {
            throw CorrectionVenteException::menuNonAjoutable();
        }

        $ligne = $this->creerLigne($commande, [
            'produit_id' => $produitId,
            'quantite' => $quantite,
            'prix_unitaire' => $voulue['prix_unitaire'],
            'est_menu' => $menuRepris,
            'commentaire' => $remplacee?->produit_id === $produitId ? $remplacee->commentaire : null,
        ], $trace, $userId);

        if (! $menuRepris) {
            return;
        }

        foreach ($remplacee->composants()->where('statut', Statut::Actif->value)->get() as $plat) {
            $this->creerLigne($commande, [
                'produit_id' => $plat->produit_id,
                'ligne_menu_id' => $ligne->id,
                'menu_section_id' => $plat->menu_section_id,
                'menu_section_libelle' => $plat->menu_section_libelle,
                'quantite' => (int) round($plat->quantite * $quantite / $remplacee->quantite),
                'prix_unitaire' => $plat->prix_unitaire,
                'commentaire' => $plat->commentaire,
            ], $trace, $userId);
        }
    }

    /**
     * @param  array<string, mixed>  $attributs
     */
    private function creerLigne(CommandeClient $commande, array $attributs, CorrectionVente $trace, string $userId): LigneCommandeClient
    {
        $ligne = $commande->lignes()->make([...$attributs, 'statut' => Statut::Actif->value]);

        // Une ligne menu ne passe ni en cuisine ni au service : ses plats, si.
        if (! $ligne->est_menu) {
            $ligne->envoyee_le = $ligne->prete_le = $ligne->servie_le = $this->dateVente($commande);
        }

        $ligne->save();

        if (! $ligne->est_menu && $trace->stock_ajuste) {
            $this->aLaDateDeLaVente($commande, fn () => $this->commandes->destockerLigne(
                $ligne, $commande->id, (int) $commande->table->pointDeVente->site_id, $userId,
            ));
        }

        return $ligne;
    }

    private function retirer(CommandeClient $commande, LigneCommandeClient $ligne, CorrectionVente $trace, string $userId): void
    {
        $lignes = $ligne->est_menu
            ? $ligne->composants()->where('statut', Statut::Actif->value)->get()->push($ligne)
            : collect([$ligne]);

        foreach ($lignes as $aRetirer) {
            // Sans fiche figée, la ligne n'a jamais rien sorti du stock.
            if ($trace->stock_ajuste && $aRetirer->estServie() && $aRetirer->fiche_technique_id !== null) {
                $this->aLaDateDeLaVente($commande, fn () => $this->annulations->recrediter($commande, $aRetirer, $trace, $userId));
            }

            $aRetirer->statut = Statut::Inactif;
            $aRetirer->save();
        }
    }

    /**
     * @param  list<array{id?: int|null, mode_de_paiement_id: int, montant: float|string}>  $voulus
     *
     * @throws CorrectionVenteException
     */
    private function appliquerPaiements(CommandeClient $commande, array $voulus, string $userId): void
    {
        $actuels = $commande->paiements()->get()->keyBy('id');
        $gardes = [];

        foreach ($voulus as $voulu) {
            $id = $voulu['id'] ?? null;

            if ($id === null) {
                $paiement = $commande->paiements()->make([
                    'mode_de_paiement_id' => $voulu['mode_de_paiement_id'],
                    'montant' => $voulu['montant'],
                ]);
                $paiement->user_id = $userId;
                $paiement->date_heure = $this->dateVente($commande);
                $paiement->save();

                continue;
            }

            $paiement = $actuels->get((int) $id);

            if ($paiement === null || in_array((int) $id, $gardes, true)) {
                throw CorrectionVenteException::paiementInconnu((int) $id);
            }

            $gardes[] = $paiement->id;
            $paiement->fill(['mode_de_paiement_id' => $voulu['mode_de_paiement_id'], 'montant' => $voulu['montant']]);

            // Le billet tendu ne vaut que pour le règlement d'origine.
            if ($paiement->isDirty()) {
                $paiement->montant_recu = null;
                $paiement->save();
            }
        }

        foreach ($actuels->except($gardes) as $paiement) {
            $paiement->delete();
        }
    }

    /** Soldée → encaissée ; sinon servie, donc impayée. La table du jour n'est jamais touchée. */
    private function alignerStatut(CommandeClient $commande, string $userId, ?Carbon $le = null): void
    {
        if ($commande->resteAPayer() > 0) {
            $commande->statut = StatutCommandeClient::Servie;
            $commande->servie_le ??= $this->dateVente($commande);
            $commande->encaisse_par = null;
            $commande->encaisse_le = null;
        } elseif (! $commande->estEncaissee()) {
            $commande->statut = StatutCommandeClient::Encaissee;
            $commande->encaisse_par = $userId;
            $commande->encaisse_le = $le ?? now();
        }

        $commande->save();
    }

    /** @throws CorrectionVenteException */
    private function sessionDeReglement(CommandeClient $commande, ?int $sessionId): SessionCaisse
    {
        $duPointDeVente = SessionCaisse::query()
            ->whereHas('caisse', fn ($caisse) => $caisse->where('point_de_vente_id', $commande->table->point_de_vente_id));

        if ($sessionId !== null) {
            $session = $duPointDeVente->find($sessionId);

            if ($session === null || $session->ouvert_le->lt($commande->sessionCaisse->ouvert_le)) {
                throw CorrectionVenteException::sessionInvalide();
            }

            return $session;
        }

        $ouvertes = $duPointDeVente
            ->where('statut', StatutSessionCaisse::Ouverte->value)
            ->where('saisie_differee', false)
            ->get();

        return $ouvertes->count() === 1 ? $ouvertes->first() : throw CorrectionVenteException::sessionIntrouvable();
    }

    /** @return Collection<int, LigneCommandeClient> */
    private function lignesDeTete(CommandeClient $commande)
    {
        return $commande->lignes()
            ->where('statut', Statut::Actif->value)
            ->whereNull('ligne_menu_id')
            ->orderBy('id')
            ->get();
    }

    /** @return list<int> */
    private function sessionsTouchees(CommandeClient $commande): array
    {
        return $commande->paiements()->whereNotNull('session_caisse_id')->pluck('session_caisse_id')
            ->push($commande->session_caisse_id)
            ->unique()->sort()->values()->all();
    }

    private function inventaireDepuis(CommandeClient $commande): bool
    {
        return Inventaire::query()
            ->where('site_id', $commande->table->pointDeVente->site_id)
            ->where('statut', StatutInventaire::Cloture->value)
            ->whereDate('date_inventaire', '>=', $this->dateVente($commande)->toDateString())
            ->exists();
    }

    private function dateVente(CommandeClient $commande): Carbon
    {
        return $commande->servie_le ?? $commande->date_heure;
    }

    /** Un mouvement de stock appartient au jour de la vente, pas à celui de la correction. */
    private function aLaDateDeLaVente(CommandeClient $commande, Closure $geste): void
    {
        $avant = Carbon::getTestNow();
        Carbon::setTestNow($this->dateVente($commande));

        try {
            $geste();
        } finally {
            Carbon::setTestNow($avant);
        }
    }

    /**
     * Photographie de la note et des caisses concernées.
     *
     * @param  list<int>  $sessionIds
     * @return array<string, mixed>
     */
    private function etat(CommandeClient $commande, array $sessionIds): array
    {
        return [
            'statut' => $commande->statut->value,
            'appartement' => $commande->appartement_nom,
            'montant_total' => (string) $commande->montant_total,
            'lignes' => $commande->lignes()->where('statut', Statut::Actif->value)->with('produit')->orderBy('id')->get()
                ->map(fn (LigneCommandeClient $l): array => [
                    'id' => $l->id,
                    'produit' => $l->produit?->libelle,
                    'quantite' => $l->quantite,
                    'prix_unitaire' => (string) $l->prix_unitaire,
                ])->all(),
            'paiements' => $commande->paiements()->with('modePaiement')->orderBy('id')->get()
                ->map(fn (Paiement $p): array => [
                    'id' => $p->id,
                    'mode' => $p->modePaiement?->libelle,
                    'montant' => (string) $p->montant,
                    'pourboire' => (string) $p->pourboire,
                    'session_caisse_id' => $p->session_caisse_id ?? $commande->session_caisse_id,
                ])->all(),
            'sessions' => SessionCaisse::query()->whereIn('id', $sessionIds)->orderBy('id')->get()
                ->map(fn (SessionCaisse $s): array => [
                    'id' => $s->id,
                    'montant_theorique' => $s->montant_theorique,
                    'ecart' => $s->ecart,
                ])->all(),
        ];
    }
}
