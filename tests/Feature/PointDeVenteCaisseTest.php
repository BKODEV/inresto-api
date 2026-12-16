<?php

declare(strict_types=1);

use App\Models\Caisse;
use App\Models\PointDeVente;
use App\Models\SessionCaisse;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

/**
 * @param  string[]  $permissions
 */
function actingAsPdvUser(array $permissions = []): User
{
    $user = User::factory()->create();
    foreach ($permissions as $name) {
        Permission::findOrCreate($name, 'api');
    }
    $user->givePermissionTo($permissions);
    Sanctum::actingAs($user);

    return $user;
}

// ── Création de PDV + caisse auto ─────────────────────────────────────────────

it('crée un point de vente doté d\'une caisse principale', function () {
    $site = Site::factory()->create();
    actingAsPdvUser(['point-de-vente.create']);

    postJson('/api/points-de-vente', [
        'site_id' => $site->id,
        'nom' => 'Restaurant Cocody',
        'type' => 'Restaurant',
    ])
        ->assertCreated()
        ->assertJsonPath('data.nom', 'Restaurant Cocody')
        ->assertJsonPath('data.caisses_count', 1);

    $pdv = PointDeVente::where('nom', 'Restaurant Cocody')->firstOrFail();
    expect($pdv->caisses()->count())->toBe(1)
        ->and($pdv->caisses()->first()->libelle)->toBe('Caisse principale');
});

it('n\'auto-crée pas de caisse pour les PDV de factory', function () {
    $pdv = PointDeVente::factory()->create();

    expect($pdv->caisses()->count())->toBe(0);
});

it('retourne le détail d\'un PDV avec ses caisses', function () {
    $pdv = PointDeVente::factory()->create();
    Caisse::factory()->count(2)->create(['point_de_vente_id' => $pdv->id]);
    actingAsPdvUser(['point-de-vente.view']);

    getJson("/api/points-de-vente/{$pdv->id}")
        ->assertOk()
        ->assertJsonPath('data.caisses_count', 2)
        ->assertJsonCount(2, 'data.caisses')
        ->assertJsonPath('data.caisses.0.sessions_count', 0);
});

// ── Liste des PDV : donnée de référence des écrans de service ─────────────────

it('liste les PDV de son périmètre à un utilisateur sans permission de paramétrage', function () {
    $monSite = Site::factory()->create();
    $autreSite = Site::factory()->create();
    $monPdv = PointDeVente::factory()->create(['site_id' => $monSite->id]);
    PointDeVente::factory()->create(['site_id' => $autreSite->id]);

    // Un serveur : il ouvre le plan de tables, pas les paramètres.
    $user = actingAsPdvUser(['table.view']);
    $user->sites()->attach($monSite->id);

    getJson('/api/points-de-vente')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $monPdv->id);
});

it('ne liste aucun PDV à un utilisateur sans site', function () {
    PointDeVente::factory()->create();
    actingAsPdvUser(['point-de-vente.view']);

    getJson('/api/points-de-vente')->assertOk()->assertJsonCount(0, 'data');
});

it('garde la fiche d\'un PDV derrière la permission de paramétrage', function () {
    $pdv = PointDeVente::factory()->create();
    $user = actingAsPdvUser(['table.view']);
    $user->sites()->attach($pdv->site_id);

    getJson("/api/points-de-vente/{$pdv->id}")->assertForbidden();
});

// ── Suppression de caisse gardée ──────────────────────────────────────────────

it('supprime une caisse sans historique', function () {
    $caisse = Caisse::factory()->create();
    actingAsPdvUser(['caisse.delete']);

    deleteJson("/api/parametres/caisses/{$caisse->id}")->assertOk();

    expect(Caisse::find($caisse->id))->toBeNull();
});

it('refuse de supprimer une caisse porteuse de sessions (409)', function () {
    $caisse = Caisse::factory()->create();
    SessionCaisse::factory()->create(['caisse_id' => $caisse->id]);
    actingAsPdvUser(['caisse.delete']);

    deleteJson("/api/parametres/caisses/{$caisse->id}")->assertStatus(409);

    expect(Caisse::find($caisse->id))->not->toBeNull();
});
