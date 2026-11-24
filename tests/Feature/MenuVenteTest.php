<?php

declare(strict_types=1);

use App\Models\Annulation;
use App\Models\BonCuisine;
use App\Models\CarteProduit;
use App\Models\CategorieProduit;
use App\Models\FicheTechnique;
use App\Models\LigneBonCuisine;
use App\Models\LigneCommandeClient;
use App\Models\LigneFicheTechnique;
use App\Models\MatierePremiere;
use App\Models\MenuSection;
use App\Models\MenuSectionProduit;
use App\Models\MouvementStock;
use App\Models\PosteCuisine;
use App\Models\Produit;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

/**
 * « Menu Midi » à 8 000 F sur la carte : entrée au choix (froid), plat au
 * choix dont un avec supplément (chaud), dessert imposé (froid). Chaque plat a
 * une fiche d'une matière, pour suivre le déstockage.
 */
function menuMidi(): object
{
    $ctx = salleContext();
    $entrees = CategorieProduit::factory()->create(['libelle' => 'Entrées']);
    $plats = CategorieProduit::factory()->create(['libelle' => 'Plats']);
    $froid = PosteCuisine::factory()->create(['point_de_vente_id' => $ctx->pdv->id, 'libelle' => 'Froid']);
    $froid->categories()->sync([$entrees->id]);
    $chaud = PosteCuisine::factory()->create(['point_de_vente_id' => $ctx->pdv->id, 'libelle' => 'Chaud']);
    $chaud->categories()->sync([$plats->id]);

    $matiere = MatierePremiere::factory()->create();
    $plat = function (string $libelle, CategorieProduit $categorie) use ($matiere): Produit {
        $produit = Produit::factory()->create(['libelle' => $libelle, 'categorie_id' => $categorie->id]);
        $fiche = FicheTechnique::factory()->create(['produit_id' => $produit->id]);
        LigneFicheTechnique::factory()->create(['fiche_technique_id' => $fiche->id, 'matiere_premiere_id' => $matiere->id, 'quantite' => 1]);

        return $produit;
    };

    $salade = $plat('Salade avocat', $entrees);
    $soupe = $plat('Soupe du jour', $entrees);
    $poulet = $plat('Poulet DG', $plats);
    $boeuf = $plat('Côte de bœuf', $plats);
    $fruits = $plat('Salade de fruits', $entrees);

    $menu = Produit::factory()->menu()->create(['libelle' => 'Menu Midi', 'categorie_id' => $plats->id]);
    CarteProduit::factory()->create(['carte_id' => $ctx->carte->id, 'produit_id' => $menu->id, 'prix_vente' => 8000]);

    $section = function (string $libelle, int $ordre, array $produits, int $nombreChoix = 1) use ($menu): MenuSection {
        $section = MenuSection::factory()->create(['produit_id' => $menu->id, 'libelle' => $libelle, 'ordre' => $ordre, 'nombre_choix' => $nombreChoix]);
        foreach ($produits as $i => [$produit, $supplement]) {
            MenuSectionProduit::factory()->create(['menu_section_id' => $section->id, 'produit_id' => $produit->id, 'supplement' => $supplement, 'ordre' => $i + 1]);
        }

        return $section;
    };

    $sEntree = $section('Entrée', 1, [[$salade, 0], [$soupe, 0]]);
    $sPlat = $section('Plat', 2, [[$poulet, 0], [$boeuf, 2000]]);
    $sDessert = $section('Dessert', 3, [[$fruits, 0]]);

    $user = actingAsServeur($ctx->site, ['commande_client.create', 'commande_client.update', 'commande_client.view', 'commande_client.marquer_pret', 'session_caisse.utiliser', 'annulation.create']);
    $commande = commandeSur($ctx, $user);

    return (object) [...(array) $ctx, ...compact('menu', 'salade', 'soupe', 'poulet', 'boeuf', 'fruits', 'sEntree', 'sPlat', 'sDessert', 'matiere', 'froid', 'chaud', 'user', 'commande')];
}

/**
 * @return array<string, mixed>
 */
function ligneMenuMidi(object $m, int $quantite = 1, ?Produit $plat = null): array
{
    return [
        'produit_id' => $m->menu->id,
        'quantite' => $quantite,
        'choix' => [
            ['section_id' => $m->sEntree->id, 'produit_id' => $m->salade->id],
            ['section_id' => $m->sPlat->id, 'produit_id' => ($plat ?? $m->boeuf)->id],
        ],
    ];
}

it('vend un menu : la ligne menu porte le prix, ses plats partent en cuisine à leur poste', function (): void {
    $m = menuMidi();

    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m)]])
        ->assertOk()
        ->assertJsonPath('data.statut', 'envoyee_en_cuisine')
        ->assertJsonPath('data.montant_total', '10000.00');

    $ligneMenu = LigneCommandeClient::query()->where('est_menu', true)->sole();
    $plats = LigneCommandeClient::query()->where('ligne_menu_id', $ligneMenu->id)->orderBy('id')->get();

    expect((float) $ligneMenu->prix_unitaire)->toBe(8000.0)
        ->and($ligneMenu->envoyee_le)->toBeNull()
        ->and($plats->pluck('produit_id')->all())->toBe([$m->salade->id, $m->boeuf->id, $m->fruits->id])
        ->and($plats->pluck('menu_section_libelle')->all())->toBe(['Entrée', 'Plat', 'Dessert'])
        ->and($plats->map(fn ($l): float => (float) $l->prix_unitaire)->all())->toBe([0.0, 2000.0, 0.0])
        ->and($plats->every(fn ($l): bool => $l->envoyee_le !== null))->toBeTrue();

    $bons = BonCuisine::query()->with('lignes')->get()->keyBy('poste_libelle');
    expect($bons->keys()->sort()->values()->all())->toBe(['Chaud', 'Froid'])
        ->and($bons['Chaud']->lignes->pluck('produit_libelle')->all())->toBe(['Côte de bœuf (Menu Midi)'])
        ->and($bons['Froid']->lignes->pluck('produit_libelle')->sort()->values()->all())->toBe(['Salade avocat (Menu Midi)', 'Salade de fruits (Menu Midi)'])
        ->and(LigneBonCuisine::query()->where('ligne_commande_client_id', $ligneMenu->id)->exists())->toBeFalse();
});

it('multiplie les plats par la quantité et regroupe un même plat pris deux fois', function (): void {
    $m = menuMidi();
    $m->sPlat->update(['nombre_choix' => 2]);
    $ligne = ligneMenuMidi($m, 2, $m->poulet);
    $ligne['choix'][] = ['section_id' => $m->sPlat->id, 'produit_id' => $m->poulet->id];

    postJson("/api/commandes-client/{$m->commande->id}/lignes", $ligne)
        ->assertCreated()
        ->assertJsonPath('data.est_menu', true)
        ->assertJsonCount(3, 'data.composants');

    expect(LigneCommandeClient::query()->where('produit_id', $m->poulet->id)->sole()->quantite)->toBe(4)
        ->and(LigneCommandeClient::query()->where('produit_id', $m->salade->id)->sole()->quantite)->toBe(2)
        ->and((float) $m->commande->fresh()->montant_total)->toBe(16000.0);
});

it('refuse des choix incohérents avec la composition', function (callable $choix): void {
    $m = menuMidi();
    $ligne = ['produit_id' => $m->menu->id, 'quantite' => 1, 'choix' => $choix($m)];

    postJson("/api/commandes-client/{$m->commande->id}/lignes", $ligne)->assertStatus(422);

    expect(LigneCommandeClient::query()->count())->toBe(0);
})->with([
    'section sans choix' => [fn (object $m): array => [['section_id' => $m->sEntree->id, 'produit_id' => $m->salade->id]]],
    'trop de choix' => [fn (object $m): array => [
        ['section_id' => $m->sEntree->id, 'produit_id' => $m->salade->id],
        ['section_id' => $m->sEntree->id, 'produit_id' => $m->soupe->id],
        ['section_id' => $m->sPlat->id, 'produit_id' => $m->poulet->id],
    ]],
    'plat hors section' => [fn (object $m): array => [
        ['section_id' => $m->sEntree->id, 'produit_id' => $m->poulet->id],
        ['section_id' => $m->sPlat->id, 'produit_id' => $m->poulet->id],
    ]],
    'section d\'un autre menu' => [fn (object $m): array => [
        ['section_id' => MenuSection::factory()->create()->id, 'produit_id' => $m->salade->id],
    ]],
]);

it('refuse un plat devenu inactif, un menu sans composition, des choix sur un produit simple', function (): void {
    $m = menuMidi();
    $m->boeuf->update(['statut' => 'inactif']);
    postJson("/api/commandes-client/{$m->commande->id}/lignes", ligneMenuMidi($m))->assertStatus(422);

    $vide = Produit::factory()->menu()->create();
    CarteProduit::factory()->create(['carte_id' => $m->carte->id, 'produit_id' => $vide->id, 'prix_vente' => 5000]);
    postJson("/api/commandes-client/{$m->commande->id}/lignes", ['produit_id' => $vide->id, 'quantite' => 1])->assertStatus(422);

    $simple = produitSurCarte($m, 1500);
    postJson("/api/commandes-client/{$m->commande->id}/lignes", [
        'produit_id' => $simple->id, 'quantite' => 1, 'choix' => [['section_id' => $m->sEntree->id, 'produit_id' => $m->salade->id]],
    ])->assertStatus(422);

    expect(LigneCommandeClient::query()->count())->toBe(0);
});

it('n\'exige pas que les plats du menu soient sur la carte', function (): void {
    $m = menuMidi();

    expect(CarteProduit::query()->where('produit_id', $m->boeuf->id)->exists())->toBeFalse();
    postJson("/api/commandes-client/{$m->commande->id}/lignes", ligneMenuMidi($m))->assertCreated();
});

it('sert les plats du menu : déstockage par leurs fiches, la note devient servie', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m)]])->assertOk();

    postJson("/api/commandes-client/{$m->commande->id}/servir")
        ->assertOk()
        ->assertJsonPath('data.statut', 'servie');

    $sorties = MouvementStock::query()->where('matiere_premiere_id', $m->matiere->id)->where('type', 'sortie_vente')->get();
    expect($sorties)->toHaveCount(3)
        ->and(LigneCommandeClient::query()->where('est_menu', true)->sole()->servie_le)->toBeNull();
});

it('reste « envoyée en cuisine » tant qu\'un plat du menu n\'est pas servi', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m)]])->assertOk();
    $entree = LigneCommandeClient::query()->where('produit_id', $m->salade->id)->sole();

    postJson("/api/commandes-client/{$m->commande->id}/servir", ['lignes' => [$entree->id]])
        ->assertOk()
        ->assertJsonPath('data.statut', 'envoyee_en_cuisine');
});

it('retire sans trace un menu au brouillon, plats compris', function (): void {
    $m = menuMidi();
    $id = postJson("/api/commandes-client/{$m->commande->id}/lignes", ligneMenuMidi($m))->json('data.id');

    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$id}")->assertOk();

    expect(LigneCommandeClient::query()->count())->toBe(0)
        ->and(Annulation::query()->count())->toBe(0)
        ->and((float) $m->commande->fresh()->montant_total)->toBe(0.0);
});

it('refuse de retirer seul un plat d\'un menu au brouillon', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/lignes", ligneMenuMidi($m))->assertCreated();
    $entree = LigneCommandeClient::query()->where('produit_id', $m->salade->id)->sole();

    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$entree->id}")->assertStatus(422);

    expect($entree->fresh())->not->toBeNull();
});

it('annule un menu parti en cuisine : motif exigé, une seule annulation, bons d\'annulation', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m)]])->assertOk();
    $ligneMenu = LigneCommandeClient::query()->where('est_menu', true)->sole();

    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$ligneMenu->id}")->assertUnprocessable()->assertJsonValidationErrors('motif');
    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$ligneMenu->id}", ['motif' => 'client parti'])->assertOk();

    expect(Annulation::query()->count())->toBe(1)
        ->and(LigneCommandeClient::query()->where('statut', 'actif')->count())->toBe(0)
        ->and((float) $m->commande->fresh()->montant_total)->toBe(0.0)
        ->and(BonCuisine::query()->where('type', 'annulation')->count())->toBe(2);
});

it('annule un menu dont un plat est servi : sort du stock exigé, remise en stock du plat servi', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m)]])->assertOk();
    $entree = LigneCommandeClient::query()->where('produit_id', $m->salade->id)->sole();
    postJson("/api/commandes-client/{$m->commande->id}/servir", ['lignes' => [$entree->id]])->assertOk();
    $ligneMenu = LigneCommandeClient::query()->where('est_menu', true)->sole();

    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$ligneMenu->id}", ['motif' => 'erreur'])->assertJsonValidationErrors('sort');
    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$ligneMenu->id}", ['motif' => 'erreur', 'sort' => 'remise_en_stock'])->assertOk();

    expect(MouvementStock::query()->where('matiere_premiere_id', $m->matiere->id)->where('type', 'entree_reception')->count())->toBe(1)
        ->and(Annulation::query()->sole()->sort)->toBe('remise_en_stock');
});

it('annule seul un plat parti en cuisine : le menu reste facturé', function (): void {
    $m = menuMidi();
    postJson("/api/commandes-client/{$m->commande->id}/envoyer-en-cuisine", ['lignes' => [ligneMenuMidi($m, 1, $m->poulet)]])->assertOk();
    $dessert = LigneCommandeClient::query()->where('produit_id', $m->fruits->id)->sole();

    deleteJson("/api/commandes-client/{$m->commande->id}/lignes/{$dessert->id}", ['motif' => 'plus faim'])->assertOk();

    expect($dessert->fresh()->statut->value)->toBe('inactif')
        ->and(LigneCommandeClient::query()->where('est_menu', true)->sole()->statut->value)->toBe('actif')
        ->and((float) $m->commande->fresh()->montant_total)->toBe(8000.0);
});
