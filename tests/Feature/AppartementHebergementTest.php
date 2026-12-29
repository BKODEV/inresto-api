<?php

declare(strict_types=1);

use App\Enums\TypeImpression;
use App\Models\ModeDePaiement;
use App\Models\Paiement;
use App\Services\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class);

/**
 * Un repas compris dans l'hébergement n'est pas encaissé par le restaurant :
 * la note doit dire quel séjour facturer, sans quoi la réception ne peut pas
 * la rapprocher. Réutilise les helpers de CommandeClientTest / PaiementRemiseTest.
 */
function modeHebergement(): ModeDePaiement
{
    return ModeDePaiement::factory()->horsTiroir()->create([
        'libelle' => 'Hébergement (prépayé)',
        'exige_appartement' => true,
    ]);
}

it('refuse un règlement par l\'hébergement sans appartement (422)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => modeHebergement()->id,
        'montant' => 5000,
    ])->assertUnprocessable()->assertJsonValidationErrors('appartement');
});

it('note sur la note l\'appartement saisi au règlement', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => modeHebergement()->id,
        'montant' => 5000,
        'appartement' => '  B12  ',
    ])->assertCreated();

    expect($commande->fresh()->appartement_nom)->toBe('B12');
});

it('ne redemande pas l\'appartement si la note le porte déjà', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);
    $commande->update(['appartement_nom' => 'A3']);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => modeHebergement()->id,
        'montant' => 5000,
    ])->assertCreated();

    expect($commande->fresh()->appartement_nom)->toBe('A3');
});

it('n\'exige pas d\'appartement pour un mode ordinaire', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => ModeDePaiement::factory()->create()->id,
        'montant' => 5000,
        'montant_recu' => 5000,
    ])->assertCreated();
});

it('note puis efface l\'appartement d\'une note ouverte', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site);
    $commande = commandeSur($ctx, $user);

    putJson("/api/commandes-client/{$commande->id}/appartement", ['appartement' => 'C7'])
        ->assertOk()
        ->assertJsonPath('data.appartement_nom', 'C7');

    putJson("/api/commandes-client/{$commande->id}/appartement", ['appartement' => ''])
        ->assertOk()
        ->assertJsonPath('data.appartement_nom', null);
});

it('refuse de modifier l\'appartement d\'une note encaissée', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site);
    $commande = commandeSur($ctx, $user, 'encaissee');

    putJson("/api/commandes-client/{$commande->id}/appartement", ['appartement' => 'C7'])
        ->assertStatus(409);
});

it('refuse la modification sans permission sur la note', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['commande_client.view']);
    $commande = commandeSur($ctx, $user);

    putJson("/api/commandes-client/{$commande->id}/appartement", ['appartement' => 'C7'])
        ->assertForbidden();
});

it('filtre les ventes par mode de paiement', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['commande_client.view', 'paiement.view']);
    $hebergement = modeHebergement();
    $especes = ModeDePaiement::factory()->create();

    $imputee = commandeSur($ctx, $user, 'encaissee');
    $payee = commandeSur($ctx, $user, 'encaissee');
    Paiement::factory()->create(['commande_client_id' => $imputee->id, 'mode_de_paiement_id' => $hebergement->id]);
    Paiement::factory()->create(['commande_client_id' => $payee->id, 'mode_de_paiement_id' => $especes->id]);

    getJson("/api/commandes-client?mode_de_paiement_id={$hebergement->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.commandes')
        ->assertJsonPath('data.commandes.0.id', $imputee->id);
});

it('imprime l\'appartement et la ligne de signature sur l\'addition', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);
    $commande->update(['appartement_nom' => 'B12']);

    $html = app(PdfService::class)->htmlTicketClient($commande->fresh(), TypeImpression::Addition);

    expect($html)->toContain('Appartement : B12')->toContain('Signature client');
});

it('n\'imprime ni appartement ni signature sur une note ordinaire', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    $html = app(PdfService::class)->htmlTicketClient($commande, TypeImpression::Addition);

    expect($html)->not->toContain('Appartement :')->not->toContain('Signature client');
});

it('expose et modifie l\'exigence d\'appartement d\'un mode de paiement', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, ['mode-de-paiement.update', 'mode-de-paiement.view']);
    $mode = ModeDePaiement::factory()->create();

    putJson("/api/parametres/modes-de-paiement/{$mode->id}", [
        'libelle' => $mode->libelle,
        'exige_appartement' => true,
    ])->assertOk()->assertJsonPath('data.exige_appartement', true);

    expect($mode->fresh()->exige_appartement)->toBeTrue();
});

it('note l\'appartement sur un paiement ordinaire, sans signature sur le reçu', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => ModeDePaiement::factory()->create()->id,
        'montant' => 5000,
        'montant_recu' => 5000,
        'appartement' => 'B12',
    ])->assertCreated();

    expect(app(PdfService::class)->htmlTicketClient($commande->fresh(), TypeImpression::Recu))
        ->toContain('Appartement : B12')
        ->not->toContain('Signature client');
});

it('partage une note entre espèces et facture d\'hébergement, signature à l\'appui', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['paiement.create', 'session_caisse.utiliser']);
    $commande = commandeServieAvecLigne($ctx, $user, 5000, 1);

    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => ModeDePaiement::factory()->create()->id,
        'montant' => 2000,
        'montant_recu' => 2000,
        'appartement' => 'B12',
    ])->assertCreated();
    postJson("/api/commandes-client/{$commande->id}/paiements", [
        'mode_de_paiement_id' => modeHebergement()->id,
        'montant' => 3000,
        'appartement' => 'B12',
    ])->assertCreated();

    expect($commande->fresh()->resteAPayer())->toEqual(0.0)
        // Seules les espèces sont attendues dans le tiroir.
        ->and($commande->sessionCaisse->fresh()->montantEnCaisse())->toEqual(2000.0)
        ->and(app(PdfService::class)->htmlTicketClient($commande->fresh(), TypeImpression::Recu))
        ->toContain('Signature client');
});

it('crée le mode « Sur facture hébergement » une seule fois, là où l\'hébergement existe', function () {
    $migration = require database_path('migrations/2026_12_29_130000_ajouter_mode_sur_facture_hebergement.php');
    $mode = fn () => ModeDePaiement::query()->where('libelle', 'Sur facture hébergement');

    $migration->up();
    expect($mode()->count())->toBe(0);

    modeHebergement();
    $migration->up();
    $migration->up();

    expect($mode()->count())->toBe(1)
        ->and($mode()->first()->exige_appartement)->toBeTrue()
        ->and($mode()->first()->compte_en_caisse)->toBeFalse();
});
