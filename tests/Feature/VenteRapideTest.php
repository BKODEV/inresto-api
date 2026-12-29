<?php

declare(strict_types=1);

use App\Models\Annulation;
use App\Models\CommandeClient;
use App\Models\ImpayeReporte;
use App\Models\ModeDePaiement;
use App\Models\Paiement;
use App\Services\PdfService;
use App\Services\RapportFermetureService;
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

it('retire de la caisse le paiement d\'une vente rapide annulée, et en garde la trace', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, [...PERMISSIONS_VENTE_RAPIDE, 'commande_client.annuler', 'annulation.create', 'commande_client.delete']);
    $produit = produitSurCarte($ctx, 5000);
    $hebergement = ModeDePaiement::factory()->horsTiroir()->create(['libelle' => 'Hébergement (prépayé)']);
    $id = postJson("/api/sessions-caisse/{$ctx->session->id}/ventes-rapides", [
        'table_id' => $ctx->table->id,
        'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        'paiements' => [['mode_de_paiement_id' => $hebergement->id, 'montant' => 5000]],
    ])->assertCreated()->json('data.id');
    expect($ctx->session->montantHorsCaisse())->toBe(5000.0);

    postJson("/api/commandes-client/{$id}/annuler", ['motif' => 'Saisie deux fois'])->assertSuccessful();

    expect($ctx->session->montantHorsCaisse())->toBe(0.0)
        ->and(Annulation::query()->sole()->motif)->toBe('Saisie deux fois — paiement annulé : 5 000 (Hébergement (prépayé))');
});

it('explique au rapport l\'écart entre l\'encaissé et le chiffre d\'affaires', function () {
    // Cas réel : 27 500 de notes soldées, une note de 10 000 payée à moitié et
    // reportée, et le paiement resté sur une note annulée.
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_VENTE_RAPIDE);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    $note = function (int $prix, int $paye, string $statut) use ($ctx, $user, $mode): CommandeClient {
        $commande = commandeServieAvecLigne($ctx, $user, $prix, 1);
        $commande->forceFill(['statut' => $statut])->save();
        Paiement::factory()->create(['commande_client_id' => $commande->id, 'mode_de_paiement_id' => $mode->id, 'montant' => $paye, 'pourboire' => 0]);

        return $commande;
    };
    $note(27500, 27500, 'encaissee');
    $reportee = $note(10000, 5000, 'servie');
    $annulee = $note(5000, 5000, 'annulee');
    $impaye = new ImpayeReporte(['commande_client_id' => $reportee->id, 'session_caisse_id' => $ctx->session->id, 'user_id' => $user->id, 'montant' => 5000, 'motif' => 'ras']);
    $impaye->save();

    $rapport = app(RapportFermetureService::class)->pour($ctx->session->fresh());

    expect($rapport['chiffre_affaires'])->toBe(27500.0)
        ->and($rapport['ventes_du_service'])->toBe(['reportees' => 10000.0, 'reprises' => 0.0, 'total' => 37500.0])
        ->and($rapport['paiements_sans_vente'])->toBe([
            ['commande_id' => $annulee->id, 'raison' => 'note annulée après paiement', 'montant' => 5000.0],
        ])
        ->and(app(PdfService::class)->htmlRapportFermeture($ctx->session->fresh()))
        ->toContain('VENDU PENDANT CE SERVICE')
        ->toContain('PAIEMENTS SANS VENTE');
});
