<?php

declare(strict_types=1);

use App\Models\CategorieMatierePremiere;
use App\Models\CategorieProduit;
use App\Models\Fournisseur;
use App\Models\MatierePremiere;
use App\Models\Role;
use App\Models\Site;
use App\Models\UniteDeMesure;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\putJson;

uses(RefreshDatabase::class);

/**
 * db:seed tourne à chaque déploiement : il ne doit ni dupliquer, ni écraser,
 * ni ressusciter ce que l'exploitation a modifié.
 */
function compterReferentiels(): array
{
    return [
        Permission::query()->count(),
        Role::query()->count(),
        Site::query()->count(),
        CategorieProduit::query()->count(),
        CategorieMatierePremiere::query()->count(),
        UniteDeMesure::query()->count(),
        MatierePremiere::withTrashed()->count(),
        Fournisseur::withTrashed()->count(),
    ];
}

it('ne crée rien de plus quand on relance db:seed', function (): void {
    test()->seed();
    $avant = compterReferentiels();

    test()->seed();

    expect(compterReferentiels())->toBe($avant);
});

it('ne recrée pas une matière ou un fournisseur supprimé en prod', function (): void {
    test()->seed();
    MatierePremiere::query()->where('libelle', 'Tomate')->firstOrFail()->delete();
    Fournisseur::query()->where('nom', 'Marché de gros Abidjan')->firstOrFail()->delete();

    test()->seed();

    expect(MatierePremiere::query()->where('libelle', 'Tomate')->exists())->toBeFalse()
        ->and(Fournisseur::query()->where('nom', 'Marché de gros Abidjan')->exists())->toBeFalse();
});

it('ne recrée pas un référentiel ou le site renommés en prod', function (): void {
    test()->seed();
    CategorieProduit::query()->where('libelle', 'Plats')->update(['libelle' => 'Plats chauds']);
    UniteDeMesure::query()->where('symbole', 'pce')->update(['symbole' => 'u', 'libelle' => 'Unité']);
    Site::query()->where('code', 'PRINCIPAL')->update(['code' => 'MARCORY', 'nom' => 'Innoplaza Marcory']);

    test()->seed();

    expect(CategorieProduit::query()->where('libelle', 'Plats')->exists())->toBeFalse()
        ->and(UniteDeMesure::query()->where('symbole', 'pce')->exists())->toBeFalse()
        ->and(Site::query()->pluck('code')->all())->toBe(['MARCORY']);
});

it('ne touche pas aux rôles réglés en prod, mais donne au super-admin les nouvelles permissions', function (): void {
    seedRbac();
    $gerant = Role::findByName('gerant', 'api');
    $gerant->update(['name' => 'manager', 'description' => 'Responsable du site', 'niveau' => 45]);
    $gerant->revokePermissionTo('parametre.view');
    // Simule une permission ajoutée au catalogue depuis le dernier déploiement.
    Permission::findByName('commande_client.view', 'api')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->seed();

    $gerant->refresh();
    expect(Role::query()->where('name', 'gerant')->exists())->toBeFalse()
        ->and($gerant->description)->toBe('Responsable du site')
        ->and($gerant->niveau)->toBe(45)
        ->and($gerant->hasPermissionTo('parametre.view'))->toBeFalse()
        ->and($gerant->hasPermissionTo('commande_client.view'))->toBeFalse()
        ->and(Role::findByName(Role::SUPER_ADMIN, 'api')->hasPermissionTo('commande_client.view'))->toBeTrue()
        ->and(Role::findByName(Role::SUPER_ADMIN, 'api')->permissions()->count())->toBe(Permission::query()->count());
});

it('ne recrée pas un rôle système renommé quand on relance inresto:install', function (): void {
    seedRbac();
    Role::findByName('gerant', 'api')->update(['name' => 'manager']);

    test()->seed(RoleSeeder::class);

    expect(Role::query()->where('name', 'gerant')->exists())->toBeFalse()
        ->and(Role::query()->count())->toBe(6);
});

it('recrée le super-admin s\'il manque, sans recréer les autres rôles', function (): void {
    seedRbac();
    Role::findByName(Role::SUPER_ADMIN, 'api')->delete();
    Role::findByName('serveur', 'api')->delete();

    test()->seed(RoleSeeder::class);

    expect(Role::query()->where('name', Role::SUPER_ADMIN)->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'serveur')->exists())->toBeFalse();
});

it('autorise le super-admin à renommer un rôle système, sauf le super-admin', function (): void {
    seedRbac();
    actingAsSuperAdmin();
    $gerant = Role::findByName('gerant', 'api');
    $superAdmin = Role::findByName(Role::SUPER_ADMIN, 'api');

    putJson("/api/roles/{$gerant->id}", ['name' => 'manager'])->assertOk()->assertJsonPath('data.name', 'manager');
    putJson("/api/roles/{$superAdmin->id}", ['name' => 'root'])->assertUnprocessable()->assertJsonValidationErrors('name');
    putJson("/api/roles/{$superAdmin->id}", ['name' => Role::SUPER_ADMIN, 'description' => 'Tous les droits'])->assertOk();
});
