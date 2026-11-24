<?php

declare(strict_types=1);

use App\Models\CommandeClient;
use App\Models\FicheTechnique;
use App\Models\LigneCommandeClient;
use App\Models\MouvementStock;
use App\Models\PointDeVente;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TableSalle;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

/**
 * Un « Menu Midi » vendu 2 fois à 8 000 F, plat avec supplément 2 000 F :
 * CA du menu = 2 × 8 000 + 2 × 2 000 = 20 000. Entrée (coût 500) et plat
 * (coût 3 000) ont une fiche ; le dessert n'en a pas. À côté, un plat vendu
 * seul (2 × 5 000, coût 1 500).
 *
 * @return array{menu: Produit, poulet: Produit}
 */
function venteMenuServie(): array
{
    $site = Site::factory()->create();
    $pdv = PointDeVente::factory()->create(['site_id' => $site->id]);
    $table = TableSalle::factory()->create(['point_de_vente_id' => $pdv->id]);
    $commande = CommandeClient::factory()->create(['table_id' => $table->id, 'statut' => 'servie', 'date_heure' => now()]);

    $platServi = function (Produit $produit, int $quantite, float $prix, ?float $cout, ?LigneCommandeClient $menu = null) use ($commande): LigneCommandeClient {
        $fiche = $cout === null ? null : FicheTechnique::factory()->create(['produit_id' => $produit->id, 'cout_matiere' => $cout]);
        $ligne = LigneCommandeClient::factory()->create([
            'commande_client_id' => $commande->id,
            'produit_id' => $produit->id,
            'ligne_menu_id' => $menu?->id,
            'fiche_technique_id' => $fiche?->id,
            'quantite' => $quantite,
            'prix_unitaire' => $prix,
        ]);
        if ($cout !== null) {
            MouvementStock::factory()->create([
                'type' => 'sortie_vente',
                'reference_type' => 'lignes_commande_client',
                'reference_id' => $ligne->id,
                'quantite' => $quantite,
                'pmp_au_moment' => $cout,
            ]);
        }

        return $ligne;
    };

    $menu = Produit::factory()->menu()->create(['libelle' => 'Menu Midi']);
    $ligneMenu = LigneCommandeClient::factory()->create([
        'commande_client_id' => $commande->id,
        'produit_id' => $menu->id,
        'est_menu' => true,
        'quantite' => 2,
        'prix_unitaire' => 8000,
    ]);
    $platServi(Produit::factory()->create(), 2, 0, 500, $ligneMenu);
    $platServi(Produit::factory()->create(), 2, 2000, 3000, $ligneMenu);
    $platServi(Produit::factory()->create(['libelle' => 'Dessert sans fiche']), 2, 0, null, $ligneMenu);

    $poulet = Produit::factory()->create(['libelle' => 'Poulet DG']);
    $platServi($poulet, 2, 5000, 1500);

    return ['menu' => $menu, 'poulet' => $poulet];
}

it('compte le menu une fois par vente, suppléments compris, sans ses plats à 0 F', function (): void {
    actingAsReportingUser(['reporting.ventes', 'reporting.global']);
    ['menu' => $menu, 'poulet' => $poulet] = venteMenuServie();

    $produits = collect(getJson('/api/reporting/ventes/produits')->assertOk()->json('data.produits'))->keyBy('produit_id');

    expect($produits->keys()->sort()->values()->all())->toBe(collect([$menu->id, $poulet->id])->sort()->values()->all())
        ->and($produits[$menu->id]['quantite_vendue'])->toEqual(2)
        ->and($produits[$menu->id]['ca'])->toEqual(20000)
        ->and($produits[$poulet->id]['ca'])->toEqual(10000);
});

it('donne au menu le coût de ses plats dans le food cost', function (): void {
    actingAsReportingUser(['reporting.food_cost', 'reporting.global']);
    ['menu' => $menu] = venteMenuServie();

    $data = getJson('/api/reporting/food-cost/produits')->assertOk()->json('data');
    $ligne = collect($data['produits'])->firstWhere('produit_id', $menu->id);

    // Le dessert sans fiche échappe à la valorisation : son CA (0) et son coût n'y sont pas.
    expect($ligne['quantite_vendue'])->toEqual(2)
        ->and($ligne['ca'])->toEqual(20000)
        ->and($ligne['cout_theorique'])->toEqual(7000)
        ->and($ligne['cout_reel'])->toEqual(7000)
        ->and($ligne['food_cost_theorique_pct'])->toEqual(35)
        ->and(collect($data['lignes_non_valorisees']['produits'])->pluck('produit')->all())->toBe(['Dessert sans fiche']);
});

it('compte le CA du menu comme valorisé dans la synthèse', function (): void {
    actingAsReportingUser(['reporting.food_cost', 'reporting.global']);
    venteMenuServie();

    $synthese = getJson('/api/reporting/food-cost/synthese')->assertOk()->json('data');

    expect($synthese['ca_total'])->toEqual(30000)
        ->and($synthese['ca_valorise'])->toEqual(30000)
        ->and($synthese['cout_theorique_total'])->toEqual(10000);
});
