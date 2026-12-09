<?php

declare(strict_types=1);

use App\Console\Commands\StockOuvertureMarcory;
use App\Enums\MouvementType;
use App\Models\MatierePremiere;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\Stock;
use App\Models\UniteDeMesure;
use Database\Seeders\CategorieMatierePremiereSeeder;
use Database\Seeders\CategorieProduitSeeder;
use Database\Seeders\MatierePremiereSeeder;
use Database\Seeders\UniteDeMesureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\artisan;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class);

/**
 * Référentiels tels qu'en production : seeders puis import des fiches INNOPLAZA.
 */
beforeEach(function (): void {
    seed([UniteDeMesureSeeder::class, CategorieMatierePremiereSeeder::class, MatierePremiereSeeder::class, CategorieProduitSeeder::class]);
    (require database_path('migrations/2026_11_19_110639_importer_fiches_techniques_innoplaza.php'))->importer();
});

function valeurStockSite(Site $site): float
{
    return (float) Stock::query()->where('site_id', $site->id)->get()
        ->sum(fn (Stock $stock): float => (float) $stock->stock_courant * (float) $stock->pmp);
}

it('reprend toutes les lignes du fichier pour sa valeur totale', function (): void {
    $total = collect(StockOuvertureMarcory::LIGNES)->sum(fn (array $ligne): float => (float) $ligne[5]);

    expect(StockOuvertureMarcory::LIGNES)->toHaveCount(134)
        ->and($total)->toEqualWithDelta(StockOuvertureMarcory::VALEUR_ATTENDUE, 0.001);
});

it('enregistre le stock d\'ouverture valorisé aux prix du fichier', function (): void {
    $site = Site::factory()->create(['code' => 'MARCORY', 'nom' => 'Innoplaza Marcory']);

    artisan('inresto:stock-ouverture-marcory')->assertSuccessful();

    $mouvements = MouvementStock::query()->where('site_id', $site->id)->get();
    expect($mouvements)->toHaveCount(134)
        ->and($mouvements->every(fn (MouvementStock $m): bool => $m->type === MouvementType::EntreeReception && $m->note === StockOuvertureMarcory::NOTE))->toBeTrue()
        ->and(valeurStockSite($site))->toEqualWithDelta(StockOuvertureMarcory::VALEUR_ATTENDUE, 1);

    // Deux lots de carottes : quantités cumulées, PMP pondéré.
    $carotte = Stock::query()->where('site_id', $site->id)
        ->whereRelation('matiere', 'libelle', 'Carotte')->firstOrFail();
    expect((float) $carotte->stock_courant)->toBe(6.0)
        ->and((float) $carotte->pmp)->toEqualWithDelta(7592 / 6, 0.0001);

    // Matière créée dans sa catégorie, à la pièce.
    $castel = MatierePremiere::query()->with(['categorie', 'unite'])->where('libelle', 'Castel')->firstOrFail();
    expect($castel->categorie->libelle)->toBe('Boissons')
        ->and($castel->unite->symbole)->toBe('pce');
});

it('n\'écrit rien en simulation', function (): void {
    Site::factory()->create(['code' => 'MARCORY', 'nom' => 'Innoplaza Marcory']);
    $matieres = MatierePremiere::query()->count();

    artisan('inresto:stock-ouverture-marcory', ['--dry-run' => true])->assertSuccessful();

    expect(MouvementStock::query()->count())->toBe(0)
        ->and(Stock::query()->count())->toBe(0)
        ->and(MatierePremiere::query()->count())->toBe($matieres);
});

it('ne s\'applique qu\'une fois par site, déploiement après déploiement', function (): void {
    Site::factory()->create(['code' => 'MARCORY', 'nom' => 'Innoplaza Marcory']);

    artisan('inresto:stock-ouverture-marcory')->assertSuccessful();
    artisan('inresto:stock-ouverture-marcory')->assertSuccessful();

    expect(MouvementStock::query()->count())->toBe(134);
});

it('ne fait rien, sans échouer, sur une instance sans site Marcory', function (): void {
    Site::factory()->create(['code' => 'PRINCIPAL', 'nom' => 'Site principal']);

    artisan('inresto:stock-ouverture-marcory')->assertSuccessful();

    expect(MouvementStock::query()->count())->toBe(0);
});

it('vise le site donné par son code', function (): void {
    Site::factory()->create(['code' => 'PRINCIPAL', 'nom' => 'Site principal']);
    $site = Site::factory()->create(['code' => 'IPM', 'nom' => 'Innoplaza']);

    artisan('inresto:stock-ouverture-marcory', ['--site' => 'IPM'])->assertSuccessful();
    artisan('inresto:stock-ouverture-marcory', ['--site' => 'INCONNU'])->assertFailed();

    expect(MouvementStock::query()->where('site_id', $site->id)->count())->toBe(134);
});

it('n\'enregistre rien si une matière existante n\'est pas dans l\'unité attendue', function (): void {
    Site::factory()->create(['code' => 'MARCORY', 'nom' => 'Innoplaza Marcory']);
    MatierePremiere::query()->where('libelle', 'Moutarde')
        ->update(['unite_de_mesure_id' => UniteDeMesure::query()->where('symbole', 'L')->value('id')]);
    $matieres = MatierePremiere::query()->count();

    artisan('inresto:stock-ouverture-marcory')->assertFailed();

    expect(MouvementStock::query()->count())->toBe(0)
        ->and(MatierePremiere::query()->count())->toBe($matieres);
});
