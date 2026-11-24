<?php

declare(strict_types=1);

use App\Models\FicheTechnique;
use App\Models\MatierePremiere;
use App\Models\MenuSection;
use App\Models\MenuSectionProduit;
use App\Models\Produit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class);

/**
 * @param  string[]  $permissions
 */
function actingAsMenuUser(array $permissions = ['produit.view', 'produit.update']): User
{
    $user = User::factory()->create();
    foreach ($permissions as $name) {
        Permission::findOrCreate($name, 'api');
    }
    $user->givePermissionTo($permissions);
    Sanctum::actingAs($user);

    return $user;
}

function platAvecFiche(string $libelle, float $cout): Produit
{
    $produit = Produit::factory()->create(['libelle' => $libelle]);
    FicheTechnique::factory()->create(['produit_id' => $produit->id])->forceFill(['cout_matiere' => $cout])->save();

    return $produit;
}

it('compose un menu en sections, dans l\'ordre transmis', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $salade = platAvecFiche('Salade avocat', 800);
    $soupe = platAvecFiche('Soupe du jour', 500);
    $poulet = platAvecFiche('Poulet DG', 2500);
    $boeuf = platAvecFiche('Côte de bœuf', 5000);

    putJson("/api/produits/{$menu->id}/composition", [
        'sections' => [
            ['libelle' => 'Entrée', 'nombre_choix' => 1, 'produits' => [['produit_id' => $salade->id], ['produit_id' => $soupe->id]]],
            ['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => $poulet->id], ['produit_id' => $boeuf->id, 'supplement' => 2000]]],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.composition.0.libelle', 'Entrée')
        ->assertJsonPath('data.composition.0.ordre', 1)
        ->assertJsonPath('data.composition.0.imposee', false)
        ->assertJsonPath('data.composition.1.produits.1.libelle', 'Côte de bœuf')
        ->assertJsonPath('data.composition.1.produits.1.supplement', '2000.00')
        ->assertJsonPath('data.cout_menu', ['min' => 3000, 'max' => 5800, 'complet' => true]);
});

it('estime le coût selon le nombre de choix et signale un plat sans fiche', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $alloco = platAvecFiche('Alloco', 300);
    $attieke = platAvecFiche('Attiéké', 200);
    $sansFiche = Produit::factory()->create(['libelle' => 'Jus maison']);

    putJson("/api/produits/{$menu->id}/composition", [
        'sections' => [
            ['libelle' => 'Accompagnements', 'nombre_choix' => 2, 'produits' => [['produit_id' => $alloco->id], ['produit_id' => $attieke->id]]],
            ['libelle' => 'Boisson', 'nombre_choix' => 1, 'produits' => [['produit_id' => $sansFiche->id]]],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.composition.1.imposee', true)
        ->assertJsonPath('data.composition.1.produits.0.a_fiche_active', false)
        ->assertJsonPath('data.cout_menu', ['min' => 400, 'max' => 600, 'complet' => false]);
});

it('modifie les sections reprises par id, crée les nouvelles et retire les absentes', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $entree = MenuSection::factory()->create(['produit_id' => $menu->id, 'libelle' => 'Entrée', 'ordre' => 1]);
    $dessert = MenuSection::factory()->create(['produit_id' => $menu->id, 'libelle' => 'Dessert', 'ordre' => 2]);
    MenuSectionProduit::factory()->create(['menu_section_id' => $entree->id]);
    MenuSectionProduit::factory()->create(['menu_section_id' => $dessert->id]);
    $plat = Produit::factory()->create();

    putJson("/api/produits/{$menu->id}/composition", [
        'sections' => [
            ['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => $plat->id]]],
            ['id' => $entree->id, 'libelle' => 'Entrée froide', 'nombre_choix' => 1, 'produits' => [['produit_id' => $plat->id]]],
        ],
    ])->assertOk();

    expect(MenuSection::query()->find($dessert->id))->toBeNull()
        ->and($entree->fresh()->libelle)->toBe('Entrée froide')
        ->and($entree->fresh()->ordre)->toBe(2)
        ->and($menu->sectionsMenu()->pluck('libelle')->all())->toBe(['Plat', 'Entrée froide'])
        ->and(MenuSectionProduit::query()->where('menu_section_id', $entree->id)->pluck('produit_id')->all())->toBe([$plat->id]);
});

it('vide la composition avec une liste de sections vide', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    MenuSection::factory()->create(['produit_id' => $menu->id]);

    putJson("/api/produits/{$menu->id}/composition", ['sections' => []])->assertOk()->assertJsonPath('data.composition', []);

    expect($menu->sectionsMenu()->count())->toBe(0);
});

it('refuse de composer un produit qui n\'est pas un menu', function (): void {
    actingAsMenuUser();
    $plat = Produit::factory()->create();

    putJson("/api/produits/{$plat->id}/composition", [
        'sections' => [['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => Produit::factory()->create()->id]]]],
    ])->assertStatus(422);
});

it('refuse un menu dans un menu, et le menu dans lui-même', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $autreMenu = Produit::factory()->menu()->create();

    foreach ([$autreMenu, $menu] as $intrus) {
        putJson("/api/produits/{$menu->id}/composition", [
            'sections' => [['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => $intrus->id]]]],
        ])->assertStatus(422);
    }

    expect($menu->sectionsMenu()->count())->toBe(0);
});

it('refuse une section d\'un autre menu, sans rien modifier', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $section = MenuSection::factory()->create(['produit_id' => $menu->id, 'libelle' => 'Entrée']);
    $etrangere = MenuSection::factory()->create();

    putJson("/api/produits/{$menu->id}/composition", [
        'sections' => [['id' => $etrangere->id, 'libelle' => 'Volée', 'nombre_choix' => 1, 'produits' => [['produit_id' => Produit::factory()->create()->id]]]],
    ])->assertStatus(422);

    expect($section->fresh())->not->toBeNull()
        ->and($etrangere->fresh()->libelle)->not->toBe('Volée');
});

it('valide la composition', function (array $section, string $erreur): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $plat = Produit::factory()->create();
    $section = array_replace(['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => $plat->id]]], $section);
    if ($section['produits'] === 'doublon') {
        $section['produits'] = [['produit_id' => $plat->id], ['produit_id' => $plat->id]];
    }

    putJson("/api/produits/{$menu->id}/composition", ['sections' => [$section]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($erreur);
})->with([
    'sans produit' => [['produits' => []], 'sections.0.produits'],
    'produit proposé deux fois' => [['produits' => 'doublon'], 'sections.0.produits'],
    'aucun choix' => [['nombre_choix' => 0], 'sections.0.nombre_choix'],
    'sans libellé' => [['libelle' => ''], 'sections.0.libelle'],
    'produit inconnu' => [['produits' => [['produit_id' => 999999]]], 'sections.0.produits.0.produit_id'],
]);

it('refuse un supplément négatif', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();

    putJson("/api/produits/{$menu->id}/composition", [
        'sections' => [['libelle' => 'Plat', 'nombre_choix' => 1, 'produits' => [['produit_id' => Produit::factory()->create()->id, 'supplement' => -500]]]],
    ])->assertUnprocessable()->assertJsonValidationErrors('sections.0.produits.0.supplement');
});

it('exige la permission de modifier les produits', function (): void {
    actingAsMenuUser(['produit.view']);
    $menu = Produit::factory()->menu()->create();

    putJson("/api/produits/{$menu->id}/composition", ['sections' => []])->assertForbidden();
});

it('renvoie la composition dans le détail d\'un menu et filtre la liste sur les menus', function (): void {
    actingAsMenuUser();
    $menu = Produit::factory()->menu()->create();
    $section = MenuSection::factory()->create(['produit_id' => $menu->id]);
    MenuSectionProduit::factory()->create(['menu_section_id' => $section->id]);
    $plat = Produit::factory()->create();

    getJson("/api/produits/{$menu->id}")->assertOk()->assertJsonCount(1, 'data.composition');
    getJson("/api/produits/{$plat->id}")->assertOk()->assertJsonMissingPath('data.composition');

    getJson('/api/produits?est_menu=1')
        ->assertOk()
        ->assertJsonCount(1, 'data.produits')
        ->assertJsonPath('data.produits.0.id', $menu->id)
        ->assertJsonPath('data.produits.0.nombre_sections', 1);
});

it('protège la nature d\'un produit : plat avec fiche, plat proposé, menu composé', function (): void {
    actingAsMenuUser();
    $platAvecFiche = platAvecFiche('Poulet DG', 2500);
    $menu = Produit::factory()->menu()->create();
    $section = MenuSection::factory()->create(['produit_id' => $menu->id]);
    $propose = Produit::factory()->create();
    MenuSectionProduit::factory()->create(['menu_section_id' => $section->id, 'produit_id' => $propose->id]);

    patchJson("/api/produits/{$platAvecFiche->id}", ['est_menu' => true])->assertStatus(409);
    patchJson("/api/produits/{$propose->id}", ['est_menu' => true])->assertStatus(409);
    patchJson("/api/produits/{$menu->id}", ['est_menu' => false])->assertStatus(409);
    patchJson("/api/produits/{$menu->id}", ['libelle' => 'Menu Midi', 'est_menu' => true])->assertOk();
});

it('refuse de supprimer un produit proposé dans un menu', function (): void {
    actingAsMenuUser(['produit.view', 'produit.update', 'produit.delete']);
    $section = MenuSection::factory()->create();
    $propose = Produit::factory()->create();
    MenuSectionProduit::factory()->create(['menu_section_id' => $section->id, 'produit_id' => $propose->id]);

    deleteJson("/api/produits/{$propose->id}")->assertStatus(409);

    $section->menu->delete();

    deleteJson("/api/produits/{$propose->id}")->assertOk();
});

it('refuse une fiche technique sur un menu', function (): void {
    actingAsMenuUser(['fichetechnique.create']);
    $menu = Produit::factory()->menu()->create();

    postJson('/api/fiches-techniques', [
        'produit_id' => $menu->id,
        'lignes_matieres' => [['matiere_premiere_id' => MatierePremiere::factory()->create()->id, 'quantite' => 1]],
    ])->assertStatus(422);

    expect(FicheTechnique::query()->where('produit_id', $menu->id)->exists())->toBeFalse();
});
