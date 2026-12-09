<?php

declare(strict_types=1);

use App\Enums\MouvementType;
use App\Models\CatalogueFournisseur;
use App\Models\ChangementUniteMatiere;
use App\Models\FicheTechnique;
use App\Models\Inventaire;
use App\Models\LigneFicheTechnique;
use App\Models\LigneInventaire;
use App\Models\LigneSousRecette;
use App\Models\MatierePremiere;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\Stock;
use App\Models\UniteDeMesure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class);

/**
 * @param  string[]  $permissions
 */
function actingAsGestionnaireUnites(array $permissions): User
{
    $user = User::factory()->create();

    foreach ($permissions as $name) {
        Permission::findOrCreate($name, 'api');
    }

    $user->givePermissionTo($permissions);
    Sanctum::actingAs($user);

    return $user;
}

beforeEach(function (): void {
    $this->kg = UniteDeMesure::factory()->create(['symbole' => 'kg', 'libelle' => 'Kilogramme']);
    $this->pce = UniteDeMesure::factory()->create(['symbole' => 'pce', 'libelle' => 'Pièce']);
    $this->riz = MatierePremiere::factory()->create([
        'libelle' => 'Riz noir',
        'unite_de_mesure_id' => $this->kg->id,
        'seuil_alerte_stock' => 1,
    ]);
});

it('laisse changer librement l\'unité d\'une matière qui n\'a encore servi nulle part', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.update']);

    putJson("/api/matieres-premieres/{$this->riz->id}", ['unite_de_mesure_id' => $this->pce->id])
        ->assertOk()
        ->assertJsonPath('data.unite_de_mesure_id', $this->pce->id)
        ->assertJsonPath('data.unite_verrouillee', false);
});

it('verrouille l\'unité d\'une matière déjà utilisée, sans gêner les autres modifications', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.update']);
    Stock::factory()->create(['matiere_premiere_id' => $this->riz->id, 'stock_courant' => 3, 'pmp' => 1000]);

    putJson("/api/matieres-premieres/{$this->riz->id}", ['unite_de_mesure_id' => $this->pce->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unite_de_mesure_id');

    putJson("/api/matieres-premieres/{$this->riz->id}", ['unite_de_mesure_id' => $this->kg->id, 'libelle' => 'Riz noir vénéré'])
        ->assertOk()
        ->assertJsonPath('data.libelle', 'Riz noir vénéré')
        ->assertJsonPath('data.unite_verrouillee', true);

    expect($this->riz->fresh()->unite_de_mesure_id)->toBe($this->kg->id);
});

it('signale dans la liste les matières dont l\'unité est verrouillée', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.view']);
    $libre = MatierePremiere::factory()->create(['libelle' => 'Ail']);
    LigneFicheTechnique::factory()->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id]);

    $matieres = collect(getJson('/api/matieres-premieres')->assertOk()->json('data.matieres_premieres'))
        ->pluck('unite_verrouillee', 'id');

    expect($matieres[$this->riz->id])->toBeTrue()
        ->and($matieres[$libre->id])->toBeFalse();
});

it('montre l\'effet du changement sans rien écrire', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.changer_unite']);
    $site = Site::factory()->create(['nom' => 'Marcory']);
    Stock::factory()->create(['matiere_premiere_id' => $this->riz->id, 'site_id' => $site->id, 'stock_courant' => 3, 'pmp' => 1000]);
    LigneFicheTechnique::factory()->count(2)->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id]);

    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite/apercu", ['unite_de_mesure_id' => $this->pce->id, 'facteur' => 2])
        ->assertOk()
        ->assertJsonPath('data.ancienne_unite.symbole', 'kg')
        ->assertJsonPath('data.nouvelle_unite.symbole', 'pce')
        ->assertJsonPath('data.stocks.0.site', 'Marcory')
        ->assertJsonPath('data.stocks.0.stock_apres', 6)
        ->assertJsonPath('data.stocks.0.pmp_apres', 500)
        ->assertJsonPath('data.fiches_techniques', 2)
        ->assertJsonPath('data.quantites_perdues', []);

    expect($this->riz->fresh()->unite_de_mesure_id)->toBe($this->kg->id)
        ->and((float) Stock::query()->value('stock_courant'))->toBe(3.0);
});

it('convertit stock, PMP, seuil, fiches, sous-recettes, catalogue et inventaire en cours', function (): void {
    $user = actingAsGestionnaireUnites(['matiere-premiere.changer_unite']);
    $stock = Stock::factory()->create(['matiere_premiere_id' => $this->riz->id, 'stock_courant' => 3, 'pmp' => 1000]);
    $mouvement = MouvementStock::factory()->create([
        'matiere_premiere_id' => $this->riz->id,
        'site_id' => $stock->site_id,
        'type' => MouvementType::EntreeReception,
        'quantite' => 3,
        'pmp_au_moment' => 1000,
    ]);
    $ficheActive = LigneFicheTechnique::factory()->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id, 'quantite' => 0.08]);
    $ficheArchivee = LigneFicheTechnique::factory()
        ->for(FicheTechnique::factory()->state(['statut' => 'archivee']))
        ->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id, 'quantite' => 0.1]);
    $sousRecette = LigneSousRecette::factory()->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id, 'quantite' => 0.5]);
    $catalogue = CatalogueFournisseur::factory()->create(['matiere_premiere_id' => $this->riz->id, 'qte_par_unite_achat' => 5]);
    $enCours = LigneInventaire::factory()->create(['matiere_premiere_id' => $this->riz->id, 'quantite_physique' => 2.5, 'quantite_theorique' => 3]);
    $cloturee = LigneInventaire::factory()
        ->for(Inventaire::factory()->cloture())
        ->create(['matiere_premiere_id' => $this->riz->id, 'quantite_physique' => 4, 'quantite_theorique' => 4]);

    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite", ['unite_de_mesure_id' => $this->pce->id, 'facteur' => 2])
        ->assertOk()
        ->assertJsonPath('data.unite_de_mesure_id', $this->pce->id)
        ->assertJsonPath('data.unite_verrouillee', true);

    $stock->refresh();
    expect((float) $stock->stock_courant)->toBe(6.0)
        ->and((float) $stock->pmp)->toBe(500.0)
        ->and((float) $this->riz->fresh()->seuil_alerte_stock)->toBe(2.0)
        ->and((float) $ficheActive->fresh()->quantite)->toBe(0.16)
        ->and($ficheActive->fresh()->unite_id)->toBe($this->pce->id)
        ->and((float) $ficheArchivee->fresh()->quantite)->toBe(0.2)
        ->and((float) $sousRecette->fresh()->quantite)->toBe(1.0)
        ->and($sousRecette->fresh()->unite_id)->toBe($this->pce->id)
        ->and((float) $catalogue->fresh()->qte_par_unite_achat)->toBe(10.0)
        ->and((float) $enCours->fresh()->quantite_physique)->toBe(5.0)
        ->and((float) $enCours->fresh()->quantite_theorique)->toBe(6.0)
        // L'historique reste dans l'ancienne unité.
        ->and((float) $cloturee->fresh()->quantite_physique)->toBe(4.0)
        ->and((float) $mouvement->fresh()->quantite)->toBe(3.0);

    $trace = ChangementUniteMatiere::query()->sole();
    expect($trace->user_id)->toBe($user->id)
        ->and($trace->ancienne_unite_id)->toBe($this->kg->id)
        ->and($trace->nouvelle_unite_id)->toBe($this->pce->id)
        ->and((float) $trace->facteur)->toBe(2.0);
});

it('refuse un facteur qui ramènerait une quantité à zéro, sans rien changer', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.changer_unite']);
    $ligne = LigneFicheTechnique::factory()->create(['matiere_premiere_id' => $this->riz->id, 'unite_id' => $this->kg->id, 'quantite' => 0.08]);

    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite", ['unite_de_mesure_id' => $this->pce->id, 'facteur' => 0.001])
        ->assertUnprocessable();

    expect($this->riz->fresh()->unite_de_mesure_id)->toBe($this->kg->id)
        ->and((float) $ligne->fresh()->quantite)->toBe(0.08)
        ->and(ChangementUniteMatiere::query()->exists())->toBeFalse();
});

it('refuse la même unité, un facteur nul et l\'absence de permission dédiée', function (): void {
    actingAsGestionnaireUnites(['matiere-premiere.changer_unite']);

    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite", ['unite_de_mesure_id' => $this->kg->id, 'facteur' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('unite_de_mesure_id');
    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite", ['unite_de_mesure_id' => $this->pce->id, 'facteur' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('facteur');

    actingAsGestionnaireUnites(['matiere-premiere.update']);
    postJson("/api/matieres-premieres/{$this->riz->id}/changement-unite", ['unite_de_mesure_id' => $this->pce->id, 'facteur' => 2])
        ->assertForbidden();
});
