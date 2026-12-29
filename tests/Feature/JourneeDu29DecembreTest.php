<?php

declare(strict_types=1);

use App\Enums\StatutCommandeClient;
use App\Models\Caisse;
use App\Models\CommandeClient;
use App\Models\ModeDePaiement;
use App\Models\PointDeVente;
use App\Models\Produit;
use App\Models\SessionCaisse;
use App\Models\Site;
use App\Models\TableSalle;
use App\Models\User;
use App\Services\SessionCaisseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

function marcoryDu29(): Caisse
{
    $site = Site::factory()->create(['nom' => 'Innoplaza Marcory']);
    $pdv = PointDeVente::factory()->create(['site_id' => $site->id]);
    foreach (['T02', 'T03', 'T06', 'T09', 'T10'] as $numero) {
        TableSalle::factory()->create(['point_de_vente_id' => $pdv->id, 'numero' => $numero, 'statut' => 'libre']);
    }
    Produit::factory()->create(['libelle' => 'Formule classique']);
    Produit::factory()->create(['libelle' => 'Formule gourmande']);
    ModeDePaiement::query()->firstOrCreate(['libelle' => 'Espèces'], ['statut' => 'actif', 'compte_en_caisse' => true]);
    ModeDePaiement::query()->firstOrCreate(['libelle' => 'Hébergement (prépayé)'], ['statut' => 'actif', 'compte_en_caisse' => false]);
    User::factory()->create(['nom' => 'BLE']);

    return Caisse::factory()->create(['point_de_vente_id' => $pdv->id, 'libelle' => 'Caisse principale']);
}

it('rétablit la session du 29/12 avec les totaux du rapport, une seule fois', function () {
    $caisse = marcoryDu29();

    artisan('inresto:journee-29-decembre')->assertSuccessful();
    artisan('inresto:journee-29-decembre')->assertSuccessful();

    $session = SessionCaisse::query()->where('caisse_id', $caisse->id)->sole();
    $encaissees = $session->commandes()->where('statut', StatutCommandeClient::Encaissee->value);
    $theorique = collect($session->theoriqueParMode())->mapWithKeys(fn ($l) => [$l['mode']->libelle => $l['theorique']]);

    expect($session->ouvert_le->format('Y-m-d H:i'))->toBe('2026-12-29 14:18')
        ->and($session->ferme_le->format('Y-m-d H:i'))->toBe('2026-12-29 15:26')
        ->and($encaissees->count())->toBe(4)
        ->and((float) $encaissees->sum('montant_total'))->toBe(27500.0)
        ->and((float) $session->commandes()->sum('montant_total'))->toBe(37500.0)
        ->and((float) $theorique['Espèces'])->toBe(12500.0)
        ->and((float) $theorique['Hébergement (prépayé)'])->toBe(20000.0)
        ->and((float) $session->ecart)->toBe(0.0)
        ->and(CommandeClient::query()->orderBy('id')->pluck('id')->all())->toBe([406, 409, 410, 411, 412])
        ->and(TableSalle::query()->where('statut', '!=', 'libre')->count())->toBe(0);
});

it('laisse les 5 000 du 2A à la prochaine ouverture de la caisse', function () {
    $caisse = marcoryDu29();
    artisan('inresto:journee-29-decembre')->assertSuccessful();

    Carbon::setTestNow('2026-12-30 08:00');
    $suivante = app(SessionCaisseService::class)->ouvrir(['caisse_id' => $caisse->id, 'fonds_initial' => 0], User::query()->first()->id);

    $note = CommandeClient::query()->findOrFail(409);
    expect($note->session_caisse_id)->toBe($suivante->id)
        ->and((float) $note->resteAPayer())->toBe(5000.0)
        ->and((float) $suivante->montantEnCaisse())->toBe(0.0);
});

it('ne fait rien sans caisse à Marcory, et n\'écrit rien si une donnée manque', function () {
    artisan('inresto:journee-29-decembre')->assertSuccessful();
    marcoryDu29();
    Produit::query()->where('libelle', 'Formule gourmande')->delete();
    artisan('inresto:journee-29-decembre')->assertFailed();

    expect(SessionCaisse::query()->count())->toBe(0)->and(CommandeClient::query()->count())->toBe(0);
});
