<?php

declare(strict_types=1);

use App\Enums\StatutTable;
use App\Models\BonCuisine;
use App\Models\FicheTechnique;
use App\Models\Inventaire;
use App\Models\LigneFicheTechnique;
use App\Models\MatierePremiere;
use App\Models\ModeDePaiement;
use App\Models\MouvementStock;
use App\Models\SessionCaisse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

/*
 * Saisie différée : rattraper une journée qui n'a pas été saisie à temps.
 *
 * Repose sur les helpers de CommandeClientTest (salleContext, actingAsServeur,
 * produitSurCarte, commandeSur) : à lancer avec ce fichier.
 */

const PERMISSIONS_RATTRAPAGE = [
    'session_caisse.saisie_differee',
    'session_caisse.utiliser',
    'commande_client.create',
    'commande_client.update',
    'commande_client.view',
    'commande_client.encaisser',
    'paiement.create',
];

function hierMidi(): Carbon
{
    return now()->subDay()->setTime(12, 0);
}

/** Ouvre une saisie différée sur la caisse du contexte, via l'API. */
function ouvrirDifferee(object $ctx, ?Carbon $debut = null): SessionCaisse
{
    $id = postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => ($debut ?? hierMidi())->toIso8601String(),
    ])->assertCreated()->json('data.id');

    return SessionCaisse::query()->findOrFail($id);
}

// ───────────────────────── ouverture ─────────────────────────

it('ouvre une saisie différée à une date passée, à côté de la session du jour', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);

    $session = ouvrirDifferee($ctx);

    expect($session->saisie_differee)->toBeTrue()
        ->and($session->ouvert_le->equalTo(hierMidi()))->toBeTrue()
        // La session du jour reste ouverte : les deux vivent côte à côte.
        ->and($ctx->session->fresh()->estOuverte())->toBeTrue();
});

it('refuse la saisie différée sans la permission dédiée (403)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, ['session_caisse.create', 'session_caisse.utiliser']);

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->toIso8601String(),
    ])->assertForbidden();
});

it('refuse une date future ou trop ancienne (422)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => now()->addHour()->toIso8601String(),
    ])->assertUnprocessable()->assertJsonValidationErrors('ouvert_le');

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => now()->subDays(40)->toIso8601String(),
    ])->assertUnprocessable()->assertJsonValidationErrors('ouvert_le');
});

it('refuse un début qui tombe dans une autre session de la caisse (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    SessionCaisse::factory()->fermee()->create([
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->subHours(2),
        'ferme_le' => hierMidi()->addHours(2),
    ]);

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->toIso8601String(),
    ])->assertStatus(409);
});

it('refuse une seconde saisie différée ouverte sur la même caisse (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    ouvrirDifferee($ctx, hierMidi()->subDay());

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->toIso8601String(),
    ])->assertStatus(409);
});

it('refuse de rattraper une date déjà couverte par un inventaire clôturé (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    Inventaire::factory()->cloture()->create([
        'site_id' => $ctx->site->id,
        'date_inventaire' => now()->toDateString(),
    ]);

    postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->toIso8601String(),
    ])->assertStatus(409);
});

// ───────────────────────── saisie ─────────────────────────

it('date toute la note à l\'ouverture de la session, sans toucher la salle ni la cuisine', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    // La table est prise aujourd'hui par un vrai client.
    commandeSur($ctx, $user);
    $ctx->table->update(['statut' => StatutTable::Occupee]);
    $produit = produitSurCarte($ctx, 20);
    $matiere = MatierePremiere::factory()->create();
    $fiche = FicheTechnique::factory()->create(['produit_id' => $produit->id]);
    LigneFicheTechnique::factory()->create([
        'fiche_technique_id' => $fiche->id,
        'matiere_premiere_id' => $matiere->id,
        'quantite' => 1,
    ]);
    $session = ouvrirDifferee($ctx);

    $id = postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertCreated()->json('data.id');

    postJson("/api/commandes-client/{$id}/envoyer-en-cuisine", [
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
    ])->assertOk()->assertJsonPath('data.statut', 'servie');

    // Rien à produire aujourd'hui : ni bon, ni KDS.
    expect(BonCuisine::where('commande_client_id', $id)->count())->toBe(0);
    getJson("/api/kds/{$ctx->pdv->id}")->assertOk()->assertJsonCount(0, 'data.tours');

    // Pas d'étape « servir » : en rattrapage, valider les plats les sert.
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    postJson("/api/commandes-client/{$id}/paiements", [
        'mode_de_paiement_id' => $mode->id,
        'montant' => 20,
    ])->assertCreated();
    // Le paiement qui solde la note différée l'encaisse : pas d'étape « Encaisser ».
    expect($session->commandes()->findOrFail($id)->statut->value)->toBe('encaissee');

    $commande = $session->commandes()->with(['lignes', 'paiements'])->findOrFail($id);
    $debut = hierMidi();

    expect($commande->date_heure->equalTo($debut))->toBeTrue()
        ->and($commande->encaisse_le->equalTo($debut))->toBeTrue()
        ->and($commande->lignes->first()->envoyee_le->equalTo($debut))->toBeTrue()
        ->and($commande->lignes->first()->servie_le->equalTo($debut))->toBeTrue()
        ->and($commande->paiements->first()->date_heure->equalTo($debut))->toBeTrue()
        ->and(MouvementStock::where('matiere_premiere_id', $matiere->id)->first()->date_mouvement->equalTo($debut))->toBeTrue()
        // La table d'aujourd'hui n'a pas bougé.
        ->and($ctx->table->fresh()->statut)->toBe(StatutTable::Occupee);
});

it('réserve l\'écriture sur une note différée aux habilités du rattrapage (403)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $session = ouvrirDifferee($ctx);
    $id = postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertCreated()->json('data.id');

    actingAsServeur($ctx->site);
    $produit = produitSurCarte($ctx);

    postJson("/api/commandes-client/{$id}/lignes", ['produit_id' => $produit->id, 'quantite' => 1])
        ->assertForbidden();
    postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertForbidden();
});

// ───────────────────────── fermeture ─────────────────────────

it('ferme une saisie différée à la date choisie, sans comptage', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $session = ouvrirDifferee($ctx);
    $fin = hierMidi()->addHours(10);

    postJson("/api/sessions-caisse/{$session->id}/fermer", ['date_fin' => $fin->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('data.saisie_differee', true)
        ->assertJsonPath('data.statut', 'fermee');

    expect($session->fresh()->ferme_le->equalTo($fin))->toBeTrue();
});

it('exige la date de fin d\'une saisie différée, et elle seule (422)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, [...PERMISSIONS_RATTRAPAGE, 'session_caisse.update']);
    $session = ouvrirDifferee($ctx);

    postJson("/api/sessions-caisse/{$session->id}/fermer", [])
        ->assertUnprocessable()->assertJsonValidationErrors('date_fin');

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", ['date_fin' => now()->toIso8601String()])
        ->assertUnprocessable()->assertJsonValidationErrors('date_fin');
});

it('refuse de fermer une saisie différée qui porte une note non encaissée (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $session = ouvrirDifferee($ctx);
    postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertCreated();

    postJson("/api/sessions-caisse/{$session->id}/fermer", ['date_fin' => hierMidi()->addHours(5)->toIso8601String()])
        ->assertStatus(409);
});

it('refuse une fin qui empiète sur une session existante (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $session = ouvrirDifferee($ctx);
    SessionCaisse::factory()->fermee()->create([
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => hierMidi()->addHours(3),
        'ferme_le' => hierMidi()->addHours(6),
    ]);

    postJson("/api/sessions-caisse/{$session->id}/fermer", ['date_fin' => hierMidi()->addHours(8)->toIso8601String()])
        ->assertStatus(409);
});

it('ne fait reprendre aucune note différée par une session ordinaire', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, [...PERMISSIONS_RATTRAPAGE, 'session_caisse.create', 'session_caisse.update']);
    $session = ouvrirDifferee($ctx);
    $id = postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertCreated()->json('data.id');

    // La session du jour se ferme puis rouvre : la note en cours de la
    // saisie différée ne doit pas la suivre.
    $ctx->session->forceFill(['statut' => 'fermee', 'ferme_le' => now()])->save();
    postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated();

    expect($session->commandes()->whereKey($id)->exists())->toBeTrue();
});

// ───────────────────────── saisie rapide ─────────────────────────

it('saisit une note complète en un envoi : servie, déstockée, réglée, encaissée, datée', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $produit = produitSurCarte($ctx, 2500);
    $matiere = MatierePremiere::factory()->create();
    $fiche = FicheTechnique::factory()->create(['produit_id' => $produit->id]);
    LigneFicheTechnique::factory()->create([
        'fiche_technique_id' => $fiche->id,
        'matiere_premiere_id' => $matiere->id,
        'quantite' => 1,
    ]);
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);
    $hebergement = ModeDePaiement::factory()->horsTiroir()->create(['exige_appartement' => true]);
    $session = ouvrirDifferee($ctx);

    $id = postJson("/api/sessions-caisse/{$session->id}/notes-differees", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 2]],
        'paiements' => [
            ['mode_de_paiement_id' => $especes->id, 'montant' => 2000],
            ['mode_de_paiement_id' => $hebergement->id, 'montant' => 3000, 'appartement' => 'B12'],
        ],
    ])->assertCreated()->assertJsonPath('data.statut', 'encaissee')->json('data.id');

    $commande = $session->commandes()->with('paiements')->findOrFail($id);

    expect($commande->date_heure->equalTo(hierMidi()))->toBeTrue()
        ->and($commande->encaisse_le->equalTo(hierMidi()))->toBeTrue()
        ->and($commande->appartement_nom)->toBe('B12')
        ->and($commande->paiements)->toHaveCount(2)
        ->and(MouvementStock::where('matiere_premiere_id', $matiere->id)->first()->date_mouvement->equalTo(hierMidi()))->toBeTrue()
        ->and(BonCuisine::count())->toBe(0);
});

it('n\'enregistre rien si le règlement ne couvre pas exactement la note (422)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $produit = produitSurCarte($ctx, 2500);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    $session = ouvrirDifferee($ctx);

    postJson("/api/sessions-caisse/{$session->id}/notes-differees", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $mode->id, 'montant' => 2000]],
    ])->assertUnprocessable();

    expect($session->commandes()->count())->toBe(0);
});

it('exige l\'appartement pour un règlement par l\'hébergement (422)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $produit = produitSurCarte($ctx, 2500);
    $hebergement = ModeDePaiement::factory()->horsTiroir()->create(['exige_appartement' => true]);
    $session = ouvrirDifferee($ctx);

    postJson("/api/sessions-caisse/{$session->id}/notes-differees", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $hebergement->id, 'montant' => 2500]],
    ])->assertUnprocessable()->assertJsonValidationErrors('paiements.0.appartement');
});

it('refuse la saisie rapide hors d\'une saisie différée, ou sans la permission', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $produit = produitSurCarte($ctx, 2500);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    $payload = [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $mode->id, 'montant' => 2500]],
    ];

    postJson("/api/sessions-caisse/{$ctx->session->id}/notes-differees", $payload)->assertStatus(409);

    $session = ouvrirDifferee($ctx);
    actingAsServeur($ctx->site);

    postJson("/api/sessions-caisse/{$session->id}/notes-differees", $payload)->assertForbidden();
});

it('n\'encaisse automatiquement qu\'une note différée soldée, pas une note du jour', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_RATTRAPAGE);
    $produit = produitSurCarte($ctx, 3000);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    $session = ouvrirDifferee($ctx);
    $id = postJson('/api/commandes-client', [
        'table_id' => $ctx->table->id,
        'session_caisse_id' => $session->id,
    ])->assertCreated()->json('data.id');
    postJson("/api/commandes-client/{$id}/envoyer-en-cuisine", [
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
    ])->assertOk();

    // Paiement partiel : la note attend la suite.
    postJson("/api/commandes-client/{$id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 1000])
        ->assertCreated();
    expect($session->commandes()->findOrFail($id)->statut->value)->toBe('servie');

    postJson("/api/commandes-client/{$id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 2000])
        ->assertCreated();
    expect($session->commandes()->findOrFail($id)->statut->value)->toBe('encaissee');

    // Note du service du jour : le paiement ne la clôt pas.
    $duJour = commandeServieAvecLigne($ctx, $user, 3000, 1);
    postJson("/api/commandes-client/{$duJour->id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 3000])
        ->assertCreated();
    expect($duJour->fresh()->statut->value)->toBe('servie');
});
