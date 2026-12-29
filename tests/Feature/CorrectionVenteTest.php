<?php

declare(strict_types=1);

use App\Enums\StatutCommandeClient;
use App\Enums\StatutInventaire;
use App\Models\CommandeClient;
use App\Models\CorrectionVente;
use App\Models\FicheTechnique;
use App\Models\Inventaire;
use App\Models\LigneCommandeClient;
use App\Models\LigneFicheTechnique;
use App\Models\MatierePremiere;
use App\Models\ModeDePaiement;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\Stock;
use App\Services\RapportFermetureService;
use App\Services\SessionCaisseService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Correction des ventes passées. Repose sur les helpers de CommandeClientTest
 * (salleContext, actingAsServeur, produitSurCarte, commandeSur).
 */

uses(RefreshDatabase::class);

/**
 * Une vente de 2 × 1000 réglée en espèces hier, dans une session fermée et
 * comptée juste (2000). Chaque plat consomme 1 unité d'une matière.
 */
function ventePassee(array $permissions = ['commande_client.corriger']): object
{
    $ctx = salleContext();
    $user = actingAsServeur($ctx->site, $permissions);
    $especes = ModeDePaiement::factory()->create(['libelle' => 'Espèces', 'compte_en_caisse' => true, 'ordre' => 1]);
    $cb = ModeDePaiement::factory()->horsTiroir()->create(['libelle' => 'Carte bancaire', 'ordre' => 2]);
    $produit = produitSurCarte($ctx, 1000);
    $matiere = MatierePremiere::factory()->create();
    $fiche = FicheTechnique::factory()->create(['produit_id' => $produit->id]);
    LigneFicheTechnique::factory()->create(['fiche_technique_id' => $fiche->id, 'matiere_premiere_id' => $matiere->id, 'quantite' => 1]);
    Stock::query()->create(['matiere_premiere_id' => $matiere->id, 'site_id' => $ctx->site->id])
        ->forceFill(['stock_courant' => 8, 'pmp' => 100])->save();

    $hier = now()->subDay()->startOfSecond();
    $ctx->session->forceFill(['ouvert_le' => $hier, 'fonds_initial' => 0])->save();
    $note = commandeSur($ctx, $user, 'encaissee');
    $note->forceFill(['montant_total' => 2000, 'date_heure' => $hier, 'servie_le' => $hier, 'encaisse_le' => $hier, 'encaisse_par' => $user->id])->save();
    $ligne = LigneCommandeClient::factory()->servie()->create([
        'commande_client_id' => $note->id, 'produit_id' => $produit->id, 'quantite' => 2,
        'prix_unitaire' => 1000, 'fiche_technique_id' => $fiche->id,
    ]);
    $paiement = $note->paiements()->make(['mode_de_paiement_id' => $especes->id, 'montant' => 2000, 'montant_recu' => 5000]);
    $paiement->forceFill(['user_id' => $user->id, 'date_heure' => $hier])->save();

    app(SessionCaisseService::class)->fermer($ctx->session->fresh(), ['rapprochements' => [
        ['mode_de_paiement_id' => $especes->id, 'montant_constate' => 2000],
        ['mode_de_paiement_id' => $cb->id, 'montant_constate' => 0],
    ]], $user->id);

    return (object) [...(array) $ctx, ...compact('user', 'especes', 'cb', 'produit', 'matiere', 'note', 'ligne', 'paiement', 'hier')];
}

/** Corps d'une correction qui ne change rien, à amender. */
function corps(object $v, array $extra = []): array
{
    return [
        'motif' => 'Erreur de saisie',
        'lignes' => [['id' => $v->ligne->id, 'produit_id' => $v->produit->id, 'quantite' => 2, 'prix_unitaire' => 1000]],
        'paiements' => [['id' => $v->paiement->id, 'mode_de_paiement_id' => $v->especes->id, 'montant' => 2000]],
        ...$extra,
    ];
}

function stockDe(object $v): float
{
    return (float) Stock::query()->where('matiere_premiere_id', $v->matiere->id)->value('stock_courant');
}

it('refuse la correction sans la permission, ou hors de son site (403)', function () {
    $v = ventePassee(['commande_client.update', 'paiement.create', 'commande_client.encaisser']);
    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v))->assertForbidden();
    postJson("/api/commandes-client/{$v->note->id}/annuler-vente", ['motif' => 'x'])->assertForbidden();
    getJson("/api/commandes-client/{$v->note->id}/corrections")->assertForbidden();

    actingAsServeur(Site::factory()->create(), ['commande_client.corriger']);
    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v))->assertForbidden();
});

it('exige un motif et un vrai changement', function () {
    $v = ventePassee();
    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, ['motif' => '']))
        ->assertUnprocessable()->assertJsonValidationErrors('motif');
    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v))->assertUnprocessable();

    expect(CorrectionVente::query()->count())->toBe(0)
        ->and((float) $v->paiement->fresh()->montant_recu)->toBe(5000.0);
});

it('change une quantité : total, stock daté de la vente, attendu et écart refaits, compté intact', function () {
    $v = ventePassee();

    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, [
        'lignes' => [['id' => $v->ligne->id, 'produit_id' => $v->produit->id, 'quantite' => 1, 'prix_unitaire' => 1000]],
        'paiements' => [['id' => $v->paiement->id, 'mode_de_paiement_id' => $v->especes->id, 'montant' => 1000]],
    ]))->assertOk()
        ->assertJsonPath('data.commande.montant_total', '1000.00')
        ->assertJsonPath('data.commande.statut', 'encaissee')
        ->assertJsonPath('data.avertissements', []);

    $session = $v->session->fresh();
    expect(stockDe($v))->toBe(9.0)
        ->and((float) $session->montant_theorique)->toBe(1000.0)
        ->and((float) $session->montant_reel)->toBe(2000.0)
        ->and((float) $session->ecart)->toBe(1000.0)
        ->and((float) $session->rapprochements()->where('mode_de_paiement_id', $v->especes->id)->value('ecart'))->toBe(1000.0)
        ->and(MouvementStock::query()->get()->every(fn ($m) => $m->date_mouvement->isSameDay($v->hier)))->toBeTrue();

    $trace = CorrectionVente::query()->sole();
    expect($trace->motif)->toBe('Erreur de saisie')
        ->and($trace->user_id)->toBe($v->user->id)
        ->and($trace->avant['montant_total'])->toBe('2000.00')
        ->and($trace->avant['lignes'][0]['quantite'])->toBe(2)
        ->and($trace->apres['montant_total'])->toBe('1000.00');

    getJson("/api/commandes-client/{$v->note->id}/corrections")->assertOk()
        ->assertJsonPath('data.corrections.0.motif', 'Erreur de saisie')
        ->assertJsonPath('data.commande.paiements.0.montant', '1000.00');
});

it('change un prix sans toucher au stock, et le mode de paiement sort l\'argent du tiroir', function () {
    $v = ventePassee();

    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, [
        'lignes' => [['id' => $v->ligne->id, 'produit_id' => $v->produit->id, 'quantite' => 2, 'prix_unitaire' => 1200]],
        'paiements' => [['id' => $v->paiement->id, 'mode_de_paiement_id' => $v->cb->id, 'montant' => 2400]],
    ]))->assertOk()->assertJsonPath('data.commande.montant_total', '2400.00');

    $session = $v->session->fresh();
    expect(stockDe($v))->toBe(8.0)
        ->and((float) $session->montant_theorique)->toBe(0.0)
        ->and((float) $session->rapprochements()->where('mode_de_paiement_id', $v->cb->id)->value('montant_theorique'))->toBe(2400.0)
        ->and($v->paiement->fresh()->montant_recu)->toBeNull();
});

it('ajoute et remplace des articles', function () {
    $v = ventePassee();
    $autre = produitSurCarte($v, 500);

    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, [
        'lignes' => [
            ['id' => $v->ligne->id, 'produit_id' => $autre->id, 'quantite' => 2, 'prix_unitaire' => 500],
            ['produit_id' => $autre->id, 'quantite' => 1, 'prix_unitaire' => 1000],
        ],
    ]))->assertOk()->assertJsonPath('data.commande.montant_total', '2000.00');

    // L'ancien article rend ses 2 unités ; l'autre n'a pas de fiche.
    expect(stockDe($v))->toBe(10.0)
        ->and($v->note->lignes()->where('statut', 'actif')->count())->toBe(2);
});

it('reprend les plats d\'un menu quand sa quantité change', function () {
    $v = ventePassee();
    $menu = LigneCommandeClient::factory()->create([
        'commande_client_id' => $v->note->id, 'produit_id' => produitSurCarte($v)->id, 'est_menu' => true, 'quantite' => 2, 'prix_unitaire' => 0,
    ]);
    LigneCommandeClient::factory()->servie()->create([
        'commande_client_id' => $v->note->id, 'produit_id' => $v->produit->id, 'ligne_menu_id' => $menu->id,
        'quantite' => 2, 'prix_unitaire' => 0, 'fiche_technique_id' => $v->ligne->fiche_technique_id,
    ]);
    $corps = corps($v);
    $corps['lignes'][] = ['id' => $menu->id, 'produit_id' => $menu->produit_id, 'quantite' => 1, 'prix_unitaire' => 0];

    postJson("/api/commandes-client/{$v->note->id}/corriger", $corps)->assertOk();

    $nouveau = $v->note->lignes()->where('statut', 'actif')->where('est_menu', true)->sole();
    expect($nouveau->composants()->sole()->quantite)->toBe(1)->and(stockDe($v))->toBe(9.0);
});

it('refuse des paiements au-delà du dû, et ne laisse rien derrière', function () {
    $v = ventePassee();

    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, [
        'lignes' => [['id' => $v->ligne->id, 'produit_id' => $v->produit->id, 'quantite' => 1, 'prix_unitaire' => 1000]],
    ]))->assertUnprocessable();

    expect(stockDe($v))->toBe(8.0)
        ->and(CorrectionVente::query()->count())->toBe(0)
        ->and($v->ligne->fresh()->statut->value)->toBe('actif');
});

it('passe une vente en impayé, puis l\'encaisse dans la session du jour sans déplacer la vente', function () {
    $v = ventePassee(['commande_client.corriger', 'reporting.ventes']);

    postJson("/api/commandes-client/{$v->note->id}/corriger", corps($v, ['paiements' => []]))->assertOk()
        ->assertJsonPath('data.commande.statut', 'servie')
        ->assertJsonPath('data.commande.impaye_session_fermee', true);
    expect((float) $v->session->fresh()->montant_theorique)->toBe(0.0);

    $caissier = actingAsServeur($v->site, ['commande_client.encaisser', 'paiement.create', 'reporting.ventes']);
    $corps = ['mode_de_paiement_id' => $v->especes->id, 'montant' => 2000, 'montant_recu' => 5000];

    // Pas de caisse ouverte : l'argent n'a nulle part où entrer.
    postJson("/api/commandes-client/{$v->note->id}/regler-impaye", $corps)->assertStatus(409);

    $jour = app(SessionCaisseService::class)->ouvrir(['caisse_id' => $v->caisse->id], $caissier->id);
    postJson("/api/commandes-client/{$v->note->id}/regler-impaye", [...$corps, 'montant' => 2500])->assertUnprocessable();
    postJson("/api/commandes-client/{$v->note->id}/regler-impaye", [...$corps, 'session_caisse_id' => $v->session->id])->assertUnprocessable();
    postJson("/api/commandes-client/{$v->note->id}/regler-impaye", [...$corps, 'montant' => 500])->assertOk()
        ->assertJsonPath('data.statut', 'servie');
    postJson("/api/commandes-client/{$v->note->id}/regler-impaye", [...$corps, 'montant' => 1500])->assertOk()
        ->assertJsonPath('data.statut', 'encaissee');

    expect($v->note->fresh()->session_caisse_id)->toBe($v->session->id)
        ->and($jour->fresh()->montantEnCaisse())->toBe(2000.0)
        ->and($v->session->fresh()->montantEnCaisse())->toBe(0.0);

    $rapport = app(RapportFermetureService::class)->pour($jour->fresh());
    expect($rapport['impayes_regles'])->toHaveCount(2)
        ->and($rapport['modes'][0]['montant'])->toBe(2000.0)
        ->and($rapport['chiffre_affaires'])->toBe(0.0);

    // CA hier, encaissement aujourd'hui.
    $hier = $v->hier->toDateString();
    $aujourdhui = now()->toDateString();
    getJson("/api/reporting/ventes/modes-paiement?periode=plage&date_debut={$aujourdhui}&date_fin={$aujourdhui}")
        ->assertOk()->assertJsonFragment(['montant_total' => 2000]);
    getJson("/api/reporting/ventes/modes-paiement?periode=plage&date_debut={$hier}&date_fin={$hier}")
        ->assertOk()->assertJsonMissing(['montant_total' => 2000]);
});

it('annule une vente : stock rendu, argent retiré de la caisse, trace complète', function () {
    $v = ventePassee(['commande_client.corriger', 'journal.view']);

    postJson("/api/commandes-client/{$v->note->id}/annuler-vente", ['motif' => 'Saisie deux fois'])->assertOk()
        ->assertJsonPath('data.commande.statut', 'annulee');

    expect(stockDe($v))->toBe(10.0)
        ->and((float) $v->session->fresh()->montant_theorique)->toBe(0.0)
        ->and(CorrectionVente::query()->sole()->avant['paiements'][0]['montant'])->toBe('2000.00');

    getJson('/api/journal?type[]=correction')->assertOk()
        ->assertJsonPath('data.evenements.0.libelle', 'Vente passée annulée');
    postJson("/api/commandes-client/{$v->note->id}/annuler-vente", ['motif' => 'encore'])->assertStatus(409);
});

it('ne touche pas au stock déjà recalé par un inventaire, et prévient aussi d\'un versement', function () {
    $v = ventePassee();
    Inventaire::factory()->create(['site_id' => $v->site->id, 'statut' => StatutInventaire::Cloture->value, 'date_inventaire' => now()->toDateString()]);
    $v->session->versements()->make(['caisse_id' => $v->caisse->id, 'montant' => 500, 'destination' => 'coffre', 'apres_fermeture' => true])
        ->forceFill(['user_id' => $v->user->id, 'date_heure' => now()])->save();

    postJson("/api/commandes-client/{$v->note->id}/annuler-vente", ['motif' => 'Doublon'])->assertOk()
        ->assertJsonCount(2, 'data.avertissements');

    expect(stockDe($v))->toBe(8.0);
});

it('refuse de corriger une note encore en service, ou la ligne d\'une autre note', function () {
    $v = ventePassee();
    $autre = CommandeClient::factory()->create(['table_id' => $v->table->id, 'session_caisse_id' => $v->session->id, 'user_id' => $v->user->id]);
    postJson("/api/commandes-client/{$autre->id}/corriger", corps($v, ['paiements' => []]))->assertStatus(409);

    $corps = corps($v);
    $corps['lignes'][0]['id'] = 999999;
    postJson("/api/commandes-client/{$v->note->id}/corriger", $corps)->assertStatus(409);
    expect($v->note->fresh()->statut)->toBe(StatutCommandeClient::Encaissee);
});
