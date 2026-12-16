<?php

declare(strict_types=1);

use App\Models\Carte;
use App\Models\CarteProduit;
use App\Models\CategorieProduit;
use App\Models\LigneCommandeClient;
use App\Models\PointDeVente;
use App\Models\Produit;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

/**
 * L'import des ventes a créé les boissons sans les poser sur la carte : la
 * commande les y met au prix pratiqué, une seule fois.
 *
 * @return array{carte: Carte, boissons: CategorieProduit}
 */
function marcoryAvecCarte(): array
{
    $site = Site::factory()->create(['nom' => 'Innoplaza Marcory', 'code' => 'IPM']);
    $pdv = PointDeVente::factory()->create(['site_id' => $site->id]);

    return [
        'carte' => Carte::factory()->active()->create(['point_de_vente_id' => $pdv->id, 'libelle' => 'Ouverture']),
        'boissons' => CategorieProduit::factory()->create(['libelle' => 'Boissons']),
    ];
}

/** @param  float[]  $prix */
function vendue(Produit $produit, array $prix): void
{
    foreach ($prix as $p) {
        LigneCommandeClient::factory()->create(['produit_id' => $produit->id, 'prix_unitaire' => $p, 'quantite' => 1]);
    }
}

it('ajoute les boissons au prix le plus pratiqué, le plus bas à égalité', function () {
    ['carte' => $carte, 'boissons' => $cat] = marcoryAvecCarte();
    $coca = Produit::factory()->create(['categorie_id' => $cat->id, 'libelle' => 'Coca-Cola']);
    $eau = Produit::factory()->create(['categorie_id' => $cat->id, 'libelle' => 'Eau plate']);
    vendue($coca, [2000, 2000, 2500]);
    vendue($eau, [3500, 3000]);

    artisan('inresto:carte-boissons-marcory')->assertSuccessful();

    expect(CarteProduit::where('carte_id', $carte->id)->where('produit_id', $coca->id)->value('prix_vente'))->toEqual(2000)
        ->and(CarteProduit::where('carte_id', $carte->id)->where('produit_id', $eau->id)->value('prix_vente'))->toEqual(3000);
});

it('laisse de côté les boissons inactives, jamais vendues, et les autres catégories', function () {
    ['carte' => $carte, 'boissons' => $cat] = marcoryAvecCarte();
    $inactive = Produit::factory()->create(['categorie_id' => $cat->id, 'statut' => 'inactif']);
    $jamais = Produit::factory()->create(['categorie_id' => $cat->id]);
    $plat = Produit::factory()->create();
    vendue($inactive, [1000]);
    vendue($plat, [9000]);

    artisan('inresto:carte-boissons-marcory')->assertSuccessful();

    expect(CarteProduit::where('carte_id', $carte->id)->count())->toBe(0);
    expect($jamais->exists)->toBeTrue();
});

it('ne refait rien une fois la carte garnie de boissons', function () {
    ['carte' => $carte, 'boissons' => $cat] = marcoryAvecCarte();
    $the = Produit::factory()->create(['categorie_id' => $cat->id, 'libelle' => 'Thé']);
    $cafe = Produit::factory()->create(['categorie_id' => $cat->id, 'libelle' => 'Café']);
    vendue($the, [2500]);
    vendue($cafe, [2500]);

    artisan('inresto:carte-boissons-marcory')->assertSuccessful();
    // Retirée à la main : elle ne doit pas revenir au déploiement suivant.
    CarteProduit::where('produit_id', $the->id)->delete();
    artisan('inresto:carte-boissons-marcory')->assertSuccessful();

    expect(CarteProduit::where('carte_id', $carte->id)->pluck('produit_id')->all())->toBe([$cafe->id]);
});

it('n\'écrit rien en simulation', function () {
    ['carte' => $carte, 'boissons' => $cat] = marcoryAvecCarte();
    vendue(Produit::factory()->create(['categorie_id' => $cat->id]), [2500]);

    artisan('inresto:carte-boissons-marcory --dry-run')->assertSuccessful();

    expect(CarteProduit::where('carte_id', $carte->id)->count())->toBe(0);
});

it('ne fait rien sans site Marcory', function () {
    Site::factory()->create(['nom' => 'Autre', 'code' => 'AUT']);

    artisan('inresto:carte-boissons-marcory')->assertSuccessful();

    expect(CarteProduit::count())->toBe(0);
});
