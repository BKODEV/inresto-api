<?php

declare(strict_types=1);

use App\Models\ImpayeReporte;
use App\Models\ModeDePaiement;
use App\Models\Paiement;
use App\Models\SessionCaisse;
use App\Services\PdfService;
use App\Services\RapportFermetureService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;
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

it('reporte une note payée en partie : l\'acompte reste dans sa caisse, le reste entre dans la suivante', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes']);
    $note = commandeServieAvecLigne($ctx, $user, 30, 1);
    $especes = ModeDePaiement::factory()->create();
    $payer = fn (int $montant) => postJson("/api/commandes-client/{$note->id}/paiements", [
        'mode_de_paiement_id' => $especes->id, 'montant' => $montant, 'montant_recu' => $montant,
    ])->assertCreated();
    $fermer = fn (int $session, float $compte) => postJson("/api/sessions-caisse/{$session}/fermer", [
        'rapprochements' => [['mode_de_paiement_id' => $especes->id, 'montant_constate' => $compte]],
        'reporter_impayes' => true,
        'motif_report' => 'Paiera demain',
    ])->assertOk();
    $ouvrir = fn (): int => postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated()->json('data.id');
    $fonds = (float) $ctx->session->fonds_initial;
    $premiere = $ctx->session->id;

    $payer(10);
    $fermer($premiere, $fonds + 10);
    expect((float) ImpayeReporte::query()->sole()->montant)->toBe(20.0);

    // Deuxième acompte, second report : chaque part reste où elle est entrée.
    $this->travel(1)->hours();
    $deuxieme = $ouvrir();
    $payer(5);
    $fermer($deuxieme, 5);

    $this->travel(1)->hours();
    $troisieme = $ouvrir();
    expect($note->fresh()->resteAPayer())->toBe(15.0);
    $payer(15);
    postJson("/api/commandes-client/{$note->id}/encaisser")->assertOk();

    $enCaisse = fn (int $id): float => SessionCaisse::findOrFail($id)->montantEnCaisse();
    expect([$enCaisse($premiere), $enCaisse($deuxieme), $enCaisse($troisieme)])->toBe([10.0, 5.0, 15.0])
        ->and((float) SessionCaisse::findOrFail($premiere)->ecart)->toBe(0.0)
        ->and((float) SessionCaisse::findOrFail($deuxieme)->ecart)->toBe(0.0);

    // Au rapport : un acompte, pas le règlement d'un impayé ancien.
    $rapport = app(RapportFermetureService::class)->pour(SessionCaisse::findOrFail($premiere));
    expect($rapport['acomptes_reportes'])->toBe([$note->id => 10.0])
        ->and($rapport['impayes_regles'])->toBe([])
        ->and(app(PdfService::class)->htmlRapportFermeture(SessionCaisse::findOrFail($premiere)))
        ->toContain('déjà payé dans cette caisse');
});

it('laisse à sa caisse le paiement d\'une vente rapide encore en cuisine à la relève', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, PERMISSIONS_FERMETURE);
    $note = commandeServieAvecLigne($ctx, $user, 30, 1);
    $note->forceFill(['statut' => 'envoyee_en_cuisine'])->save();
    $especes = ModeDePaiement::factory()->create();
    Paiement::factory()->create(['commande_client_id' => $note->id, 'mode_de_paiement_id' => $especes->id, 'montant' => 30, 'pourboire' => 0]);
    $avant = $ctx->session->montantEnCaisse();

    postJson("/api/sessions-caisse/{$ctx->session->id}/fermer", fermetureAZero())->assertOk();
    $suivante = postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated()->json('data.id');

    expect($note->fresh()->session_caisse_id)->toBe($suivante)
        ->and($avant)->toBe(30.0)
        ->and($ctx->session->fresh()->montantEnCaisse())->toBe(30.0)
        ->and(SessionCaisse::findOrFail($suivante)->montantEnCaisse())->toBe(0.0);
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

it('garde une note reportée dans les ventes de sa session, avec l\'acompte reçu ici', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, [...PERMISSIONS_FERMETURE, 'session_caisse.reporter_impayes', 'commande_client.view', 'paiement.view']);
    $note = commandeServieAvecLigne($ctx, $user, 30, 1);
    $especes = ModeDePaiement::factory()->create();
    $payer = fn (int $montant) => postJson("/api/commandes-client/{$note->id}/paiements", [
        'mode_de_paiement_id' => $especes->id, 'montant' => $montant, 'montant_recu' => $montant,
    ])->assertCreated();
    $premiere = $ctx->session->id;
    $ventes = fn (int $session): array => collect(getJson("/api/commandes-client?ventes_session_id={$session}&avec_paiements=1")->assertOk()->json('data.commandes'))
        ->mapWithKeys(fn (array $c): array => [$c['id'] => [$c['situation_session'], (float) $c['reste_a_payer'], $c['paiements'][0]['session_caisse_id']]])
        ->all();

    $payer(10);
    expect($ventes($premiere))->toBe([$note->id => ['vendue', 20.0, null]]);

    postJson("/api/sessions-caisse/{$premiere}/fermer", fermetureAZero(['reporter_impayes' => true, 'motif_report' => 'Paiera demain']))->assertOk();
    expect($ventes($premiere))->toBe([$note->id => ['reportee', 20.0, $premiere]]);

    $this->travel(1)->hours();
    $suivante = postJson('/api/sessions-caisse', ['caisse_id' => $ctx->caisse->id])->assertCreated()->json('data.id');
    $payer(20);
    postJson("/api/commandes-client/{$note->id}/encaisser")->assertOk();

    expect($ventes($premiere)[$note->id])->toBe(['reportee', 0.0, $premiere])
        ->and($ventes($suivante)[$note->id])->toBe(['reprise', 0.0, $premiere]);
});

it('écarte des ventes de la session les notes annulées ou encore en cuisine sans paiement', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['commande_client.view']);
    commandeServieAvecLigne($ctx, $user, 30, 1)->forceFill(['statut' => 'annulee'])->save();
    commandeServieAvecLigne($ctx, $user, 30, 1)->forceFill(['statut' => 'envoyee_en_cuisine'])->save();
    $vendue = commandeServieAvecLigne($ctx, $user, 30, 1);

    expect(getJson("/api/commandes-client?ventes_session_id={$ctx->session->id}")->assertOk()->json('data.commandes.*.id'))->toBe([$vendue->id]);
});
