<?php

declare(strict_types=1);

use App\Models\ImpayeReporte;
use App\Models\ModeDePaiement;
use App\Models\Paiement;
use App\Models\SessionCaisse;
use App\Services\RapportFermetureService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\postJson;

/*
 * Report des impayés : un résident a mangé, paiera demain. La note passe sur la
 * session suivante au lieu de bloquer la fermeture.
 *
 * Repose sur les helpers de CommandeClientTest (salleContext, actingAsServeur,
 * commandeSur, produitSurCarte) et de PaiementRemiseTest
 * (commandeServieAvecLigne) : à lancer avec ces fichiers.
 */

uses(RefreshDatabase::class);

const PERMISSIONS_FERMETURE = [
    'session_caisse.create',
    'session_caisse.update',
    'session_caisse.utiliser',
    'paiement.create',
    'commande_client.encaisser',
];

/** Fermeture sans rien en caisse : tous les modes actifs comptés à zéro. */
function fermetureAZero(array $extra = []): array
{
    return [
        'rapprochements' => ModeDePaiement::query()->where('statut', 'actif')->get()
            ->map(fn (ModeDePaiement $mode): array => ['mode_de_paiement_id' => $mode->id, 'montant_constate' => 0])
            ->all(),
        ...$extra,
    ];
}

it('refuse toujours de fermer sur une note servie non réglée, sans report (409)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    commandeServieAvecLigne($ctx, $user, 30, 1);

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero())->assertStatus(409);
});

it('refuse le report sans la permission dédiée (422)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_FERMETURE);
    commandeServieAvecLigne($ctx, $user, 30, 1);

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero([
        'reporter_impayes' => true,
        'motif_report' => 'Résident B12',
    ]))->assertUnprocessable()->assertJsonValidationErrors('reporter_impayes');
});

it('exige un motif pour reporter (422)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    commandeServieAvecLigne($ctx, $user, 30, 1);

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero(['reporter_impayes' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors('motif_report');
});

it('ferme en reportant, puis la session suivante reprend la note et l\'encaisse', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    $note = commandeServieAvecLigne($ctx, $user, 30, 1);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero([
        'reporter_impayes' => true,
        'motif_report' => 'Résident B12, paiera demain',
    ]))->assertOk();

    $impaye = ImpayeReporte::query()->sole();
    expect($impaye->commande_client_id)->toBe($note->id)
        ->and((float) $impaye->montant)->toBe(30.0)
        ->and($impaye->user_id)->toBe($user->id)
        ->and($impaye->session_reprise_id)->toBeNull();

    // Tant qu'aucune session ne l'a reprise, l'argent n'a pas de tiroir.
    postJson("/api/commandes-client/{$note->id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 30])
        ->assertStatus(409);

    $suivante = postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated()->json('data.id');

    expect($note->fresh()->session_caisse_id)->toBe($suivante)
        ->and($impaye->fresh()->session_reprise_id)->toBe($suivante);

    postJson("/api/commandes-client/{$note->id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 30])
        ->assertCreated();
    postJson("/api/commandes-client/{$note->id}/encaisser")->assertOk();

    // L'argent tombe dans la session qui encaisse, pas dans celle qui a reporté.
    expect(Paiement::query()->sole()->commande->session_caisse_id)->toBe($suivante);
});

it('refuse de reporter une note déjà entamée par un paiement (409)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    $note = commandeServieAvecLigne($ctx, $user, 30, 1);
    $mode = ModeDePaiement::factory()->horsTiroir()->create();
    postJson("/api/commandes-client/{$note->id}/paiements", ['mode_de_paiement_id' => $mode->id, 'montant' => 10])
        ->assertCreated();

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero([
        'reporter_impayes' => true,
        'motif_report' => 'Résident B12',
    ]))->assertStatus(409);

    expect(ImpayeReporte::count())->toBe(0);
});

it('liste les impayés reportés et repris au rapport de fermeture', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    commandeServieAvecLigne($ctx, $user, 30, 1);

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero([
        'reporter_impayes' => true,
        'motif_report' => 'Résident B12',
    ]))->assertOk();
    $suivante = postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated()->json('data.id');

    $service = app(RapportFermetureService::class);

    expect($service->pour($ctx->session->fresh())['impayes_reportes'])->toHaveCount(1)
        ->and($service->pour(SessionCaisse::findOrFail($suivante))['impayes_repris'])->toHaveCount(1);
});

it('n\'admet aucun report depuis une saisie différée (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, ['session_caisse.saisie_differee', 'session_caisse.reporter_impayes']);
    $id = postJson('/api/sessions-caisse/differee', [
        'caisse_id' => $ctx->caisse->id,
        'ouvert_le' => now()->subDay()->toIso8601String(),
    ])->assertCreated()->json('data.id');

    postJson("/api/sessions-caisse/{$id}/fermer", [
        'date_fin' => now()->subHours(20)->toIso8601String(),
        'reporter_impayes' => true,
        'motif_report' => 'Résident',
    ])->assertStatus(409);
});
