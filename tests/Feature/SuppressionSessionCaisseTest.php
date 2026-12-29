<?php

declare(strict_types=1);

use App\Enums\StatutTable;
use App\Models\CommandeClient;
use App\Models\LigneCommandeClient;
use App\Models\SessionCaisse;
use App\Models\Versement;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\deleteJson;

/*
 * Supprimer une session ouverte par erreur. Repose sur les helpers de
 * CommandeClientTest (salleContext, actingAsServeur, commandeSur) : à lancer
 * avec ce fichier.
 */

uses(RefreshDatabase::class);

it('supprime une session ouverte par erreur, avec ses notes vides, et rend la table', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['session_caisse.supprimer']);
    $note = commandeSur($ctx, $user);
    $ctx->table->update(['statut' => StatutTable::Occupee]);

    deleteJson("/api/sessions-caisse/{$ctx->session->id}")->assertOk();

    expect(SessionCaisse::find($ctx->session->id))->toBeNull()
        ->and(CommandeClient::find($note->id))->toBeNull()
        ->and($ctx->table->fresh()->statut)->toBe(StatutTable::Libre);
});

it('refuse la suppression sans la permission dédiée (403)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, ['session_caisse.update', 'session_caisse.delete']);

    deleteJson("/api/sessions-caisse/{$ctx->session->id}")->assertForbidden();

    expect(SessionCaisse::find($ctx->session->id))->not->toBeNull();
});

it('refuse de supprimer une session où une note porte des plats (409)', function () {
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, ['session_caisse.supprimer']);
    $note = commandeSur($ctx, $user);
    LigneCommandeClient::factory()->create(['commande_client_id' => $note->id]);

    deleteJson("/api/sessions-caisse/{$ctx->session->id}")->assertStatus(409);

    expect(SessionCaisse::find($ctx->session->id))->not->toBeNull();
});

it('refuse de supprimer une session fermée ou dont de l\'argent est sorti (409)', function () {
    $ctx = salleContext();
    actingAsServeur($ctx->site, ['session_caisse.supprimer']);
    Versement::factory()->create(['caisse_id' => $ctx->caisse->id, 'session_caisse_id' => $ctx->session->id]);

    deleteJson("/api/sessions-caisse/{$ctx->session->id}")->assertStatus(409);

    $fermee = SessionCaisse::factory()->fermee()->create(['caisse_id' => $ctx->caisse->id]);
    deleteJson("/api/sessions-caisse/{$fermee->id}")->assertStatus(409);
});
