<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatutInventaire;
use App\Exceptions\ChangementUniteException;
use App\Models\CatalogueFournisseur;
use App\Models\ChangementUniteMatiere;
use App\Models\LigneFicheTechnique;
use App\Models\LigneInventaire;
use App\Models\LigneSousRecette;
use App\Models\MatierePremiere;
use App\Models\Stock;
use App\Models\UniteDeMesure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Changement de l'unité de stockage d'une matière déjà utilisée.
 *
 * L'application n'applique aucune conversion entre unités : changer seulement
 * l'étiquette rendrait faux le stock, le PMP, les fiches et le catalogue. Le
 * changement passe donc par un facteur (1 ancienne unité = facteur nouvelles)
 * qui convertit d'un bloc tout ce qui se lit dans l'unité COURANTE :
 *
 * - stock de chaque site (× facteur) et PMP (÷ facteur) : la valeur est inchangée ;
 * - seuil d'alerte ;
 * - lignes de TOUTES les versions de fiches (une annulation recrédite selon la
 *   fiche figée, même archivée) et de sous-recettes ;
 * - facteur d'achat du catalogue fournisseur ;
 * - lignes des inventaires en cours.
 *
 * L'historique (mouvements, réceptions, commandes, inventaires clôturés) n'est
 * pas réécrit : ses quantités restent dans l'ancienne unité, ses valeurs
 * restent justes. {@see ChangementUniteMatiere} trace le changement.
 */
class ChangementUniteMatiereService
{
    /**
     * Tables où une matière laisse des données exprimées dans son unité.
     *
     * @var array<string, string> table => libellé
     */
    private const USAGES = [
        'stocks' => 'stock',
        'mouvements_stock' => 'mouvements de stock',
        'lignes_fiche_technique' => 'fiches techniques',
        'lignes_sous_recette' => 'sous-recettes',
        'catalogue_fournisseur' => 'catalogue fournisseur',
        'lignes_inventaire' => 'inventaires',
        'lignes_reception' => 'réceptions',
        'lignes_commande_fournisseur' => 'commandes fournisseur',
    ];

    /**
     * Où la matière est déjà utilisée (vide : son unité se change librement).
     *
     * @return list<string>
     */
    public function usages(MatierePremiere $matiere): array
    {
        return collect(self::USAGES)
            ->filter(fn (string $_libelle, string $table): bool => DB::table($table)->where('matiere_premiere_id', $matiere->id)->exists())
            ->values()
            ->all();
    }

    /**
     * Sous-requête booléenne « unité verrouillée », à ajouter à une liste de
     * matières sans requête par ligne.
     */
    public static function expressionUniteVerrouillee(): Expression
    {
        $exists = collect(array_keys(self::USAGES))
            ->map(fn (string $table): string => "exists (select 1 from {$table} where {$table}.matiere_premiere_id = matieres_premieres.id)")
            ->implode(' or ');

        return DB::raw("({$exists}) as unite_verrouillee");
    }

    /**
     * Ce que le changement ferait, sans rien écrire.
     *
     * @return array{
     *     ancienne_unite: array{id: int, symbole: string},
     *     nouvelle_unite: array{id: int, symbole: string},
     *     facteur: float,
     *     seuil_alerte: array{avant: float, apres: float},
     *     stocks: list<array{site: string, stock_avant: float, stock_apres: float, pmp_avant: float, pmp_apres: float}>,
     *     fiches_techniques: int,
     *     sous_recettes: int,
     *     catalogue_fournisseur: int,
     *     inventaires_en_cours: int,
     *     quantites_perdues: list<string>
     * }
     */
    public function apercu(MatierePremiere $matiere, UniteDeMesure $nouvelle, float $facteur): array
    {
        $matiere->loadMissing('unite');
        $ancienne = $matiere->unite;
        $perdues = [];

        $lignesFiches = $this->lignesFiches($matiere);
        foreach ($lignesFiches as $ligne) {
            if ($this->perdue((float) $ligne->quantite, $facteur)) {
                $perdues[] = "fiche « {$ligne->ficheTechnique?->produit?->libelle} » v{$ligne->ficheTechnique?->version} : {$ligne->quantite} {$ancienne->symbole}";
            }
        }

        $lignesSousRecettes = $this->lignesSousRecettes($matiere);
        foreach ($lignesSousRecettes as $ligne) {
            if ($this->perdue((float) $ligne->quantite, $facteur)) {
                $perdues[] = "sous-recette « {$ligne->sousRecette?->libelle} » : {$ligne->quantite} {$ancienne->symbole}";
            }
        }

        $catalogue = $this->catalogue($matiere);
        foreach ($catalogue as $ligne) {
            if ($this->perdue((float) $ligne->qte_par_unite_achat, $facteur)) {
                $perdues[] = "catalogue « {$ligne->fournisseur?->nom} » : {$ligne->qte_par_unite_achat} {$ancienne->symbole} par unité d'achat";
            }
        }

        $stocks = Stock::query()->with('site')->where('matiere_premiere_id', $matiere->id)->get()
            ->map(fn (Stock $stock): array => [
                'site' => (string) $stock->site?->nom,
                'stock_avant' => (float) $stock->stock_courant,
                'stock_apres' => $this->quantite((float) $stock->stock_courant, $facteur),
                'pmp_avant' => (float) $stock->pmp,
                'pmp_apres' => $this->pmp((float) $stock->pmp, $facteur),
            ])
            ->values()
            ->all();

        return [
            'ancienne_unite' => ['id' => $ancienne->id, 'symbole' => $ancienne->symbole],
            'nouvelle_unite' => ['id' => $nouvelle->id, 'symbole' => $nouvelle->symbole],
            'facteur' => $facteur,
            'seuil_alerte' => [
                'avant' => (float) $matiere->seuil_alerte_stock,
                'apres' => $this->quantite((float) $matiere->seuil_alerte_stock, $facteur),
            ],
            'stocks' => $stocks,
            'fiches_techniques' => $lignesFiches->pluck('fiche_technique_id')->unique()->count(),
            'sous_recettes' => $lignesSousRecettes->count(),
            'catalogue_fournisseur' => $catalogue->count(),
            'inventaires_en_cours' => $this->lignesInventairesEnCours($matiere)->count(),
            'quantites_perdues' => $perdues,
        ];
    }

    /**
     * Change l'unité et convertit tout ce qui s'exprime dans l'unité courante.
     * Atomique ; refusé si une quantité non nulle tomberait à zéro.
     *
     * @throws ChangementUniteException
     */
    public function changer(MatierePremiere $matiere, UniteDeMesure $nouvelle, float $facteur, ?string $userId): MatierePremiere
    {
        if ($matiere->unite_de_mesure_id === $nouvelle->id) {
            throw ChangementUniteException::memeUnite();
        }

        $perdues = $this->apercu($matiere, $nouvelle, $facteur)['quantites_perdues'];

        if ($perdues !== []) {
            throw ChangementUniteException::quantitesPerdues($perdues);
        }

        return DB::transaction(function () use ($matiere, $nouvelle, $facteur, $userId): MatierePremiere {
            // Verrou des lignes de stock : aucune vente ni réception ne
            // s'intercale entre la lecture et la conversion.
            $stocks = Stock::query()->where('matiere_premiere_id', $matiere->id)->lockForUpdate()->get();

            foreach ($stocks as $stock) {
                $stock->stock_courant = $this->quantite((float) $stock->stock_courant, $facteur);
                $stock->pmp = $this->pmp((float) $stock->pmp, $facteur);
                $stock->save();
            }

            foreach ($this->lignesFiches($matiere) as $ligne) {
                $ligne->quantite = $this->quantite((float) $ligne->quantite, $facteur);
                $ligne->unite_id = $nouvelle->id;
                $ligne->save();
            }

            foreach ($this->lignesSousRecettes($matiere) as $ligne) {
                $ligne->quantite = $this->quantite((float) $ligne->quantite, $facteur);
                $ligne->unite_id = $nouvelle->id;
                $ligne->save();
            }

            foreach ($this->catalogue($matiere) as $ligne) {
                $ligne->qte_par_unite_achat = $this->quantite((float) $ligne->qte_par_unite_achat, $facteur);
                $ligne->save();
            }

            foreach ($this->lignesInventairesEnCours($matiere) as $ligne) {
                $ligne->quantite_physique = $this->quantite((float) $ligne->quantite_physique, $facteur);
                $ligne->quantite_theorique = $this->quantite((float) $ligne->quantite_theorique, $facteur);
                $ligne->save();
            }

            ChangementUniteMatiere::query()->create([
                'matiere_premiere_id' => $matiere->id,
                'user_id' => $userId,
                'ancienne_unite_id' => $matiere->unite_de_mesure_id,
                'nouvelle_unite_id' => $nouvelle->id,
                'facteur' => $facteur,
            ]);

            $matiere->unite_de_mesure_id = $nouvelle->id;
            $matiere->seuil_alerte_stock = $this->quantite((float) $matiere->seuil_alerte_stock, $facteur);
            $matiere->save();

            return $matiere->load(['categorie', 'unite']);
        });
    }

    /**
     * @return Collection<int, LigneFicheTechnique>
     */
    private function lignesFiches(MatierePremiere $matiere): Collection
    {
        return LigneFicheTechnique::query()->with('ficheTechnique.produit')
            ->where('matiere_premiere_id', $matiere->id)->get();
    }

    /**
     * @return Collection<int, LigneSousRecette>
     */
    private function lignesSousRecettes(MatierePremiere $matiere): Collection
    {
        return LigneSousRecette::query()->with('sousRecette')
            ->where('matiere_premiere_id', $matiere->id)->get();
    }

    /**
     * @return Collection<int, CatalogueFournisseur>
     */
    private function catalogue(MatierePremiere $matiere): Collection
    {
        return CatalogueFournisseur::query()->with('fournisseur')
            ->where('matiere_premiere_id', $matiere->id)->get();
    }

    /**
     * @return Collection<int, LigneInventaire>
     */
    private function lignesInventairesEnCours(MatierePremiere $matiere): Collection
    {
        return LigneInventaire::query()
            ->where('matiere_premiere_id', $matiere->id)
            ->whereHas('inventaire', fn ($query) => $query->where('statut', StatutInventaire::EnCours->value))
            ->get();
    }

    private function quantite(float $quantite, float $facteur): float
    {
        return round($quantite * $facteur, 3);
    }

    private function pmp(float $pmp, float $facteur): float
    {
        return round($pmp / $facteur, 4);
    }

    private function perdue(float $quantite, float $facteur): bool
    {
        return $quantite > 0 && $this->quantite($quantite, $facteur) === 0.0;
    }
}
