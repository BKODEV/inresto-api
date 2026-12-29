<?php

declare(strict_types=1);

use App\Console\Commands\ConvertirVentesDifferees;
use App\Console\Commands\ImporterVentesDifferees;
use App\Enums\MouvementType;
use App\Enums\Statut;
use App\Enums\StatutCommandeClient;
use App\Enums\StatutSessionCaisse;
use App\Models\Caisse;
use App\Models\CommandeClient;
use App\Models\FicheTechnique;
use App\Models\LigneCommandeClient;
use App\Models\MatierePremiere;
use App\Models\ModeDePaiement;
use App\Models\MouvementStock;
use App\Models\Paiement;
use App\Models\PointDeVente;
use App\Models\Produit;
use App\Models\Role;
use App\Models\SessionCaisse;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\CategorieMatierePremiereSeeder;
use Database\Seeders\CategorieProduitSeeder;
use Database\Seeders\MatierePremiereSeeder;
use Database\Seeders\UniteDeMesureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\artisan;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class);

/**
 * Écrit un .xlsx minimal (texte en ligne, nombres) : lignes => colonne => valeur.
 *
 * @param  array<int, array<string, string|int|float>>  $lignes
 */
function classeurPointFinancier(array $lignes, string $feuille = 'COMPLET'): string
{
    $xml = fn (string $s): string => htmlspecialchars($s, ENT_XML1);
    $rows = '';

    foreach ($lignes as $numero => $cellules) {
        $rows .= "<row r=\"{$numero}\">";

        foreach ($cellules as $colonne => $valeur) {
            $rows .= is_string($valeur)
                ? "<c r=\"{$colonne}{$numero}\" t=\"inlineStr\"><is><t>{$xml($valeur)}</t></is></c>"
                : "<c r=\"{$colonne}{$numero}\"><v>{$valeur}</v></c>";
        }

        $rows .= '</row>';
    }

    $chemin = tempnam(sys_get_temp_dir(), 'pf').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($chemin, ZipArchive::CREATE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$feuille.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rows.'</sheetData></worksheet>');
    $zip->close();

    return $chemin;
}

/**
 * Dossier de CSV de ventes pour l'import : nom de fichier => lignes.
 *
 * @param  array<string, list<list<string|int>>>  $fichiers
 */
function dossierVentes(array $fichiers): string
{
    $dossier = sys_get_temp_dir().'/ventes-'.uniqid();
    File::ensureDirectoryExists($dossier);

    foreach ($fichiers as $nom => $lignes) {
        $contenu = implode(';', ConvertirVentesDifferees::ENTETES)."\n";

        foreach ($lignes as $ligne) {
            $contenu .= implode(';', $ligne)."\n";
        }

        File::put("{$dossier}/{$nom}", $contenu);
    }

    return $dossier;
}

beforeEach(function (): void {
    seedRbac();
    seed([UniteDeMesureSeeder::class, CategorieMatierePremiereSeeder::class, MatierePremiereSeeder::class, CategorieProduitSeeder::class]);

    $this->site = Site::factory()->create(['code' => 'IPM', 'nom' => 'Innoplaza Marcory']);
    $this->pointDeVente = PointDeVente::factory()->create(['site_id' => $this->site->id]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::SUPER_ADMIN);
});

describe('conversion du point financier', function (): void {
    it('produit une ligne par article, rattachée à sa note, sans les totaux', function (): void {
        $classeur = classeurPointFinancier([
            1 => ['A' => 'POINT FINANCIER'],
            5 => ['A' => 'Date', 'B' => 'Service', 'C' => 'Logement', 'D' => 'Détail', 'E' => 'Quantité', 'F' => 'Montant', 'I' => 'Statut'],
            6 => ['A' => 46341, 'B' => 'SOIR', 'C' => '7A3', 'D' => 'Oeuf en folie ', 'E' => 1, 'F' => 4500, 'G' => 4500, 'I' => 'Payé'],
            7 => ['D' => 'Verre de vin  CONDOR', 'E' => 2, 'F' => 5000, 'G' => 10000],
            8 => ['C' => 'TOTAL SERVICE DU SOIR', 'G' => 14500],
            9 => ['A' => 46342, 'B' => 'PDJ', 'C' => '6B1 Justin', 'D' => 'Formule classique', 'E' => 1, 'F' => 5000, 'I' => 'compris '],
            10 => ['C' => '6B1 Justin', 'D' => 'Bouteille eau', 'F' => 3000, 'G' => 6000, 'I' => 'Réglé'],
            11 => ['C' => '4A', 'D' => 'Formule gourmande'],
            12 => ['B' => 'TOTAL DU SERVICE DU PDJ', 'G' => 11000],
            // Article sans logement en tête de service : note anonyme.
            13 => ['B' => 'SOIR', 'D' => 'Mocktail', 'E' => 1, 'F' => 5000, 'I' => 'Payé'],
        ]);
        $sortie = sys_get_temp_dir().'/ventes-'.uniqid().'.csv';

        artisan('inresto:ventes-differees:convertir', ['fichier' => $classeur, '--sortie' => $sortie])
            ->expectsOutputToContain('1 ligne(s) rejetée(s)')
            ->assertSuccessful();

        expect(explode("\n", trim(File::get($sortie))))->toBe([
            'date;service;note;client;libelle;quantite;prix_unitaire;reglement;ligne_source',
            '2026-11-15;soir;1;7A3;"Oeuf en folie";1;4500;paye;6',
            '2026-11-15;soir;1;7A3;"Verre de vin CONDOR";2;5000;paye;7',
            '2026-11-16;pdj;1;"6B1 Justin";"Formule classique";1;5000;compris;9',
            // Quantité absente : déduite du total.
            '2026-11-16;pdj;2;"6B1 Justin";"Bouteille eau";2;3000;paye;10',
            '2026-11-16;soir;1;"Client non précisé";Mocktail;1;5000;paye;13',
        ]);
    });

    it('refuse un classeur sans la feuille demandée', function (): void {
        $classeur = classeurPointFinancier([1 => ['A' => 'Date']], 'Autre');

        artisan('inresto:ventes-differees:convertir', ['fichier' => $classeur])->assertFailed();
    });
});

describe('import des ventes', function (): void {
    it('enregistre chaque jour comme une session de caisse dédiée, au prix du fichier', function (): void {
        $dossier = dossierVentes(['a.csv' => [
            ['2026-11-16', 'pdj', 1, '6B1 Justin Salomon', 'Formule classique', 1, 5000, 'compris', 9],
            ['2026-11-16', 'pdj', 2, '1A', 'Formule classique (comprise) + supplément', 1, 7500, 'paye', 10],
            ['2026-11-16', 'soir', 1, '7A3', 'Heineken', 3, 2500, 'paye', 20],
            ['2026-11-16', 'soir', 1, '7A3', 'Plat du jour', 1, 8000, 'paye', 21],
            ['2026-11-17', 'midi', 1, 'Client extérieur', 'Coca', 1, 2000, 'paye', 30],
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertSuccessful();

        $caisse = Caisse::query()->where('libelle', ImporterVentesDifferees::CAISSE)->sole();
        $sessions = SessionCaisse::query()->where('caisse_id', $caisse->id)->orderBy('ouvert_le')->get();

        expect($caisse->statut)->toBe(Statut::Inactif)
            ->and($sessions)->toHaveCount(2)
            ->and($sessions[0]->ouvert_le->format('Y-m-d H:i'))->toBe('2026-11-16 06:00')
            ->and($sessions[0]->ferme_le->format('Y-m-d H:i'))->toBe('2026-11-16 23:30')
            ->and($sessions[0]->statut)->toBe(StatutSessionCaisse::Fermee)
            ->and($sessions[0]->notes)->toBe(ImporterVentesDifferees::MARQUEUR.'2026-11-16')
            // Seules les espèces sont attendues dans le tiroir.
            ->and((float) $sessions[0]->montant_theorique)->toBe(2500.0 + 7500.0 + 8000.0);

        $commandes = CommandeClient::query()->with('lignes.produit')->orderBy('date_heure')->get();
        expect($commandes)->toHaveCount(4)
            ->and($commandes->every(fn (CommandeClient $c): bool => $c->statut === StatutCommandeClient::Encaissee))->toBeTrue()
            ->and($commandes[0]->date_heure->format('Y-m-d H:i'))->toBe('2026-11-16 08:00')
            ->and($commandes[0]->appartement_nom)->toBe('6B1')
            ->and($commandes[0]->appartement_a_verifier)->toBeTrue()
            ->and($commandes[2]->date_heure->format('H:i'))->toBe('20:00')
            ->and($commandes[3]->appartement_nom)->toBeNull();

        // Le prix est celui du fichier, pas celui d'une carte.
        $platDuJour = $commandes[2]->lignes->firstWhere('produit.libelle', 'Plat du jour');
        expect((float) $platDuJour->prix_unitaire)->toBe(8000.0);

        // Ligne composée : formule incluse dans l'hébergement + supplément réglé.
        $hebergement = ModeDePaiement::query()->where('libelle', ImporterVentesDifferees::MODE_HEBERGEMENT)->sole();
        $especes = ModeDePaiement::query()->where('libelle', ImporterVentesDifferees::MODE_ESPECES)->sole();
        expect($hebergement->compte_en_caisse)->toBeFalse()
            ->and($commandes[1]->lignes->pluck('produit.libelle')->all())->toBe(['Formule classique', 'Supplément petit-déjeuner'])
            ->and(Paiement::query()->where('commande_client_id', $commandes[1]->id)->pluck('montant', 'mode_de_paiement_id')->map(fn ($m) => (float) $m)->all())
            ->toBe([$hebergement->id => 5000.0, $especes->id => 2500.0]);
    });

    it('crée les boissons manquantes avec leur fiche et déstocke au jour de la vente', function (): void {
        MatierePremiere::query()->where('libelle', 'Heineken')->exists()
            || MatierePremiere::factory()->create(['libelle' => 'Heineken']);
        $dossier = dossierVentes(['a.csv' => [
            ['2026-11-16', 'soir', 1, '7A3', 'Heineken', 3, 2500, 'paye', 20],
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertSuccessful();

        $heineken = Produit::query()->where('libelle', 'Heineken')->sole();
        $fiche = FicheTechnique::query()->with('lignesMatiere.matierePremiere')->where('produit_id', $heineken->id)->sole();
        $matiere = MatierePremiere::query()->where('libelle', 'Heineken')->sole();
        $mouvement = MouvementStock::query()->where('matiere_premiere_id', $matiere->id)->sole();

        expect($heineken->categorie->libelle)->toBe('Boissons')
            ->and($fiche->lignesMatiere->sole()->matierePremiere->is($matiere))->toBeTrue()
            ->and($mouvement->type)->toBe(MouvementType::SortieVente)
            ->and((float) $mouvement->quantite)->toBe(3.0)
            ->and($mouvement->reference_type)->toBe((new LigneCommandeClient)->getMorphClass())
            ->and($mouvement->date_mouvement->format('Y-m-d H:i'))->toBe('2026-11-16 20:00');
    });

    it('fait de l\'ancien « Petit-déjeuner INNOPLAZA » la formule classique, fiche comprise', function (): void {
        $ancien = Produit::factory()->create(['libelle' => ImporterVentesDifferees::ANCIEN_PETIT_DEJEUNER]);
        $dossier = dossierVentes(['a.csv' => [
            ['2026-11-16', 'pdj', 1, '6B1', 'Formule classique', 1, 5000, 'compris', 9],
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertSuccessful();

        expect($ancien->fresh()->libelle)->toBe('Formule classique')
            ->and($ancien->fresh()->categorie->libelle)->toBe('Petit-déjeuner')
            ->and(Produit::query()->where('libelle', 'Formule classique')->count())->toBe(1)
            ->and(LigneCommandeClient::query()->sole()->produit_id)->toBe($ancien->id);
    });

    it('n\'importe qu\'une fois chaque jour, et prend un jour répété dans l\'export le plus récent', function (): void {
        $premier = dossierVentes(['2026-11-15_2026-11-16.csv' => [
            ['2026-11-16', 'soir', 1, '7A3', 'Bock', 1, 2500, 'paye', 20],
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $premier])->assertSuccessful();
        artisan('inresto:ventes-differees:importer', ['--dossier' => $premier])
            ->expectsOutputToContain('Aucun nouveau jour')
            ->assertSuccessful();

        $suite = dossierVentes([
            '2026-11-15_2026-11-16.csv' => [['2026-11-17', 'soir', 1, '7A3', 'Bock', 1, 2500, 'paye', 20]],
            '2026-11-17_2026-11-18.csv' => [
                ['2026-11-17', 'soir', 1, '7A3', 'Bock', 2, 2500, 'paye', 5],
                ['2026-11-18', 'soir', 1, '7A3', 'Bock', 1, 2500, 'paye', 6],
            ],
        ]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $suite])->assertSuccessful();
        artisan('inresto:ventes-differees:importer', ['--dossier' => $premier])->assertSuccessful();

        expect(SessionCaisse::query()->count())->toBe(3)
            ->and(CommandeClient::query()->count())->toBe(3)
            ->and((float) CommandeClient::query()->whereDate('date_heure', '2026-11-17')->sole()->montant_total)->toBe(5000.0);
    });

    it('garde les impayés à leur jour et fait entrer l\'argent au jour du règlement', function (): void {
        $dossier = dossierVentes(['a.csv' => [
            ['2026-12-23', 'pdj', 1, '2A', 'Formule classique', 1, 5000, 'compris', 1],
            ['2026-12-23', 'pdj', 1, '2A', 'Formule gourmande', 2, 7500, 'paye_le:2026-12-26', 2],
            ['2026-12-23', 'soir', 1, '2B', 'Burger', 1, 8500, 'impaye', 3],
            ['2026-12-26', 'midi', 1, 'Mme Rose', 'Coca', 1, 2000, 'virement', 4],
            ['2026-12-26', 'midi', 2, '3A', 'Coca', 1, 2000, 'carte', 5],
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertSuccessful();

        [$le23, $le26] = SessionCaisse::query()->orderBy('ouvert_le')->get()->all();
        $notes = CommandeClient::query()->orderBy('id')->get();

        expect($le23->estOuverte())->toBeFalse()
            ->and((float) $le23->montant_theorique)->toBe(0.0)
            ->and((float) $le26->montant_theorique)->toBe(15000.0)
            ->and($notes[0]->statut)->toBe(StatutCommandeClient::Encaissee)
            ->and($notes[0]->session_caisse_id)->toBe($le23->id)
            ->and($notes[0]->encaisse_le->toDateString())->toBe('2026-12-26')
            ->and($notes[1]->statut)->toBe(StatutCommandeClient::Servie)
            ->and($notes[1]->resteAPayer())->toBe(8500.0)
            ->and(ModeDePaiement::query()->whereIn('libelle', ['Virement', 'Carte bancaire'])->where('compte_en_caisse', false)->count())->toBe(2);
    });

    it('refuse un règlement à une date qui n\'est pas importée', function (): void {
        $dossier = dossierVentes(['a.csv' => [['2026-12-23', 'pdj', 1, '2A', 'Coca', 1, 2000, 'paye_le:2026-12-26', 1]]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertFailed();
        expect(CommandeClient::query()->count())->toBe(0);
    });

    it('n\'écrit rien en simulation', function (): void {
        $dossier = dossierVentes(['a.csv' => [['2026-11-16', 'soir', 1, '7A3', 'Heineken', 1, 2500, 'paye', 20]]]);
        $produits = Produit::query()->count();

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier, '--dry-run' => true])->assertSuccessful();

        expect(SessionCaisse::query()->count())->toBe(0)
            ->and(CommandeClient::query()->count())->toBe(0)
            ->and(MouvementStock::query()->count())->toBe(0)
            ->and(Produit::query()->count())->toBe($produits);
    });

    it('n\'importe rien si un libellé est inconnu ou une quantité non entière', function (array $ligne, string $message): void {
        $dossier = dossierVentes(['a.csv' => [
            ['2026-11-16', 'soir', 1, '7A3', 'Heineken', 1, 2500, 'paye', 20],
            $ligne,
        ]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])
            ->expectsOutputToContain($message)
            ->assertFailed();

        expect(SessionCaisse::query()->count())->toBe(0)
            ->and(Produit::query()->where('libelle', 'Heineken')->exists())->toBeFalse();
    })->with([
        'libellé inconnu' => [['2026-11-16', 'soir', 1, '7A3', 'Pizza royale', 1, 9000, 'paye', 21], 'Pizza royale'],
        'quantité décimale' => [['2026-11-16', 'soir', 1, '7A3', 'Bock', 1.5, 2500, 'paye', 21], 'non entière'],
        'décomposition fausse' => [['2026-11-16', 'pdj', 1, '1A', 'Formule gourmande + eau', 1, 9000, 'paye', 21], 'décomposition'],
    ]);

    it('ne fait rien, sans échouer, sur une instance sans site Marcory', function (): void {
        $this->site->update(['nom' => 'Site principal', 'code' => 'PRINCIPAL']);
        $dossier = dossierVentes(['a.csv' => [['2026-11-16', 'soir', 1, '7A3', 'Bock', 1, 2500, 'paye', 20]]]);

        artisan('inresto:ventes-differees:importer', ['--dossier' => $dossier])->assertSuccessful();

        expect(SessionCaisse::query()->count())->toBe(0);
    });

    it('reconnaît tous les libellés des points financiers versionnés', function (): void {
        $inconnus = collect(File::glob(database_path('data/ventes-differees/*.csv')))
            ->flatMap(fn (string $fichier): array => array_slice(array_map(fn (string $l) => str_getcsv($l, ';', '"', ''), file($fichier, FILE_IGNORE_NEW_LINES)), 1))
            ->map(fn (array $ligne): string => ImporterVentesDifferees::cle($ligne[4]))
            ->reject(fn (string $cle): bool => isset(ImporterVentesDifferees::CORRESPONDANCES[$cle]))
            ->unique()
            ->values();

        $produitsInconnus = collect(ImporterVentesDifferees::CORRESPONDANCES)->flatten(1)->pluck(0)->unique()
            ->reject(fn (string $produit): bool => isset(ImporterVentesDifferees::PRODUITS[$produit]))
            ->values();

        expect($inconnus->all())->toBe([])
            ->and($produitsInconnus->all())->toBe([]);
    });
});
