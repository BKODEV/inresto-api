<?php

declare(strict_types=1);

use App\Models\ModeDePaiement;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\postJson;

/*
 * Vente rapide en plein service : note envoyée en cuisine et réglée d'avance,
 * encaissée d'elle-même une fois servie. Repose sur les helpers de
 * CommandeClientTest (salleContext, actingAsServeur, produitSurCarte) : à
 * lancer avec ce fichier.
 */

uses(RefreshDatabase::class);

const PERMISSIONS_VENTE_RAPIDE = [
    'commande_client.create',
    'commande_client.update',
    'commande_client.view',
    'paiement.create',
    'session_caisse.utiliser',
];

it('envoie la vente en cuisine réglée d\'avance, puis l\'encaisse une fois servie', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_VENTE_RAPIDE);
    $produit = produitSurCarte($ctx, 2500);
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);

    $reponse = postJson("/api/sessions-caisse/{$ctx->session->id}/ventes-rapides", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 2]],
        'paiements' => [['mode_de_paiement_id' => $especes->id, 'montant' => 5000, 'montant_recu' => 10000]],
    ])->assertCreated()->assertJsonPath('data.statut', 'envoyee_en_cuisine');

    $id = $reponse->json('data.id');
    $commande = $ctx->session->commandes()->with('paiements')->findOrFail($id);

    expect($commande->paiements)->toHaveCount(1)
        ->and((float) $commande->paiements->first()->montant_recu)->toBe(10000.0)
        ->and($commande->resteAPayer())->toBeLessThanOrEqual(0.0);

    postJson("/api/commandes-client/{$id}/servir")->assertOk()->assertJsonPath('data.statut', 'encaissee');
});

it('n\'enregistre rien si le règlement ne couvre pas exactement la vente (422)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_VENTE_RAPIDE);
    $produit = produitSurCarte($ctx, 2500);
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);

    postJson("/api/sessions-caisse/{$ctx->session->id}/ventes-rapides", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $especes->id, 'montant' => 2000]],
    ])->assertUnprocessable();

    expect($ctx->session->commandes()->count())->toBe(0);
});

it('refuse la vente rapide sans le droit d\'encaisser (403)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site);
    $produit = produitSurCarte($ctx, 2500);
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);

    postJson("/api/sessions-caisse/{$ctx->session->id}/ventes-rapides", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $especes->id, 'montant' => 2500]],
    ])->assertForbidden();
});

it('refuse la vente rapide sur une saisie différée (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, PERMISSIONS_VENTE_RAPIDE);
    $produit = produitSurCarte($ctx, 2500);
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);
    $ctx->session->forceFill(['saisie_differee' => true])->save();

    postJson("/api/sessions-caisse/{$ctx->session->id}/ventes-rapides", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $especes->id, 'montant' => 2500]],
    ])->assertStatus(409);
});

it('garde la règle ordinaire : pas de paiement sur une note encore en cuisine', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_VENTE_RAPIDE);
    $commande = commandeSur($ctx, $user, 'envoyee_en_cuisine');
    $especes = ModeDePaiement::factory()->create(['compte_en_caisse' => true]);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => $especes->id,
        'montant' => 1000,
    ])->assertStatus(422);
});
