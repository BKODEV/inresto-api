<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CarteStatut;
use App\Enums\Statut;
use App\Models\Carte;
use App\Models\CarteProduit;
use App\Models\CategorieProduit;
use App\Models\LigneCommandeClient;
use App\Models\Produit;
use App\Models\Site;
use App\Services\OrdreService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Met sur la carte active d'INNOPLAZA Marcory les boissons créées par l'import
 * des ventes différées.
 *
 * L'import a créé les boissons comme produits sans les poser sur une carte :
 * une vente historique n'en a pas besoin, mais un serveur ne peut commander
 * que ce qui y figure. Chaque boisson active est ajoutée au prix le plus
 * pratiqué dans les ventes (à égalité, le plus bas) ; une boisson jamais vendue
 * est laissée de côté, faute de prix connu.
 *
 * Idempotente : dès que la carte porte au moins une boisson, la commande ne
 * fait plus rien — une boisson retirée ensuite à la main ne revient donc pas au
 * déploiement suivant. Sans site Marcory, elle ne fait rien.
 *
 *   php artisan inresto:carte-boissons-marcory --dry-run
 *   php artisan inresto:carte-boissons-marcory [--site=CODE]
 */
#[Signature('inresto:carte-boissons-marcory
    {--site= : Code du site (par défaut : le site dont le nom ou le code contient « Marcory »)}
    {--dry-run : Affiche ce qui serait ajouté, sans rien écrire}')]
#[Description('Ajoute à la carte active de Marcory les boissons issues de l\'import des ventes, au prix pratiqué.')]
class CarteBoissonsMarcory extends Command
{
    public const CATEGORIE = 'Boissons';

    public function handle(OrdreService $ordre): int
    {
        $site = $this->site();

        if ($site === null) {
            return $this->option('site') ? self::FAILURE : self::SUCCESS;
        }

        $categorie = CategorieProduit::query()->where('libelle', self::CATEGORIE)->first();
        $carte = Carte::query()
            ->where('statut', CarteStatut::Active->value)
            ->whereHas('pointDeVente', fn (Builder $pdv) => $pdv->where('site_id', $site->id))
            ->orderBy('id')
            ->first();

        if ($categorie === null || $carte === null) {
            $this->warn("Pas de catégorie « Boissons » ou pas de carte active sur « {$site->nom} » : rien à faire.");

            return self::SUCCESS;
        }

        if ($this->section($carte->id, $categorie->id)->exists()) {
            $this->info("La carte « {$carte->libelle} » porte déjà des boissons : rien à faire.");

            return self::SUCCESS;
        }

        $boissons = Produit::query()
            ->where('categorie_id', $categorie->id)
            ->where('statut', Statut::Actif->value)
            ->orderBy('libelle')
            ->get();

        $lignes = [];
        $sansPrix = [];
        foreach ($boissons as $boisson) {
            $prix = $this->prixPratique($boisson->id);
            if ($prix === null) {
                $sansPrix[] = $boisson->libelle;

                continue;
            }
            $lignes[] = [$boisson, $prix];
        }

        $this->table(
            ['Boisson', 'Prix'],
            array_map(fn (array $ligne): array => [$ligne[0]->libelle, number_format($ligne[1], 0, ',', ' ')], $lignes),
        );
        if ($sansPrix !== []) {
            $this->warn('Jamais vendues, donc sans prix, non ajoutées : '.implode(', ', $sansPrix));
        }

        if ($this->option('dry-run')) {
            $this->info(count($lignes)." boisson(s) seraient ajoutées à « {$carte->libelle} » (simulation).");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($lignes, $carte, $categorie, $ordre): void {
            foreach ($lignes as [$boisson, $prix]) {
                CarteProduit::query()->create([
                    'carte_id' => $carte->id,
                    'produit_id' => $boisson->id,
                    'prix_vente' => $prix,
                    'ordre' => $ordre->placer(fn (): Builder => $this->section($carte->id, $categorie->id), null),
                ]);
            }
        });

        $this->info(count($lignes)." boisson(s) ajoutée(s) à la carte « {$carte->libelle} ».");

        return self::SUCCESS;
    }

    /** Lignes de la carte dont le produit appartient à la catégorie. */
    private function section(int $carteId, int $categorieId): Builder
    {
        return CarteProduit::query()
            ->where('carte_id', $carteId)
            ->whereHas('produit', fn (Builder $q) => $q->where('categorie_id', $categorieId));
    }

    /** Prix de vente le plus fréquent du produit ; à égalité, le plus bas. */
    private function prixPratique(int $produitId): ?float
    {
        $prix = LigneCommandeClient::query()
            ->where('produit_id', $produitId)
            ->where('statut', Statut::Actif->value)
            ->select('prix_unitaire', DB::raw('count(*) as ventes'))
            ->groupBy('prix_unitaire')
            ->orderByDesc('ventes')
            ->orderBy('prix_unitaire')
            ->value('prix_unitaire');

        return $prix === null ? null : (float) $prix;
    }

    /**
     * Le site visé : celui de --site, sinon l'unique site dont le nom ou le code
     * contient « Marcory ». Null (avec un message) si aucun ne convient.
     */
    private function site(): ?Site
    {
        $code = $this->option('site');

        if ($code) {
            $site = Site::query()->where('code', $code)->first();

            if ($site === null) {
                $this->error("Aucun site de code « {$code} ».");
            }

            return $site;
        }

        $sites = Site::query()
            ->where(fn ($query) => $query->whereLike('nom', '%marcory%')->orWhereLike('code', '%marcory%'))
            ->get();

        if ($sites->count() === 1) {
            return $sites->first();
        }

        $this->warn($sites->isEmpty()
            ? 'Aucun site « Marcory » sur cette instance : boissons non ajoutées. Préciser --site=CODE pour le viser.'
            : 'Plusieurs sites « Marcory » ('.$sites->pluck('code')->join(', ').') : préciser --site=CODE.');

        return null;
    }
}
