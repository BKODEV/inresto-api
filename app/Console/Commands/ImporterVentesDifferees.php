<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Statut;
use App\Enums\StatutFicheTechnique;
use App\Models\Caisse;
use App\Models\CategorieProduit;
use App\Models\CommandeClient;
use App\Models\FicheTechnique;
use App\Models\LigneCommandeClient;
use App\Models\MatierePremiere;
use App\Models\ModeDePaiement;
use App\Models\MouvementStock;
use App\Models\PointDeVente;
use App\Models\Produit;
use App\Models\Role;
use App\Models\SessionCaisse;
use App\Models\Site;
use App\Models\TableSalle;
use App\Models\User;
use App\Services\CommandeClientService;
use App\Services\CorrectionVenteService;
use App\Services\FicheTechniqueService;
use App\Services\PaiementService;
use App\Services\SessionCaisseService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Enregistre les ventes saisies hors logiciel (points financiers Excel convertis
 * par {@see ConvertirVentesDifferees}) comme si elles avaient été passées en
 * caisse le jour même.
 *
 * Pour chaque jour : une session de caisse sur une caisse dédiée « Saisie
 * différée » (inactive, pour ne jamais gêner la caisse réelle), ouverte à 6 h et
 * fermée à 23 h 30 en forçage (rien n'a été compté) ; une note encaissée par
 * client et par service, sur une table technique archivée. Le reporting
 * rattache le chiffre d'affaires au jour d'ouverture de la session : il tombe
 * donc au bon jour.
 *
 * Choix arrêtés avec l'exploitant :
 * - le prix est celui du fichier, pas celui de la carte ;
 * - les ventes DÉSTOCKENT (via le service du plat, comme en salle) : le stock
 *   d'ouverture saisi en décembre représente l'état à l'ouverture. Les
 *   mouvements sont datés du jour de la vente ;
 * - « réglé » → Espèces ; « compris » (petit-déjeuner inclus dans
 *   l'hébergement) → mode « Hébergement (prépayé) », hors tiroir : compté dans
 *   le CA, jamais attendu en caisse ;
 * - « impaye » : la note reste servie et due, à son jour ; « paye_le:DATE » :
 *   impayé réglé en espèces ce jour-là, l'argent entrant dans la caisse de ce
 *   jour ({@see CorrectionVenteService::reglerImpaye()}) ;
 * - le logement (« 7A3 ») va dans `appartement_nom`, marqué à vérifier, en
 *   attendant la liaison avec le système d'hébergement.
 *
 * Les produits absents du catalogue sont créés ({@see self::PRODUITS}), avec une
 * fiche technique quand la matière vendue est connue (bouteilles). Un libellé du
 * fichier sans correspondance ({@see self::CORRESPONDANCES}) bloque tout
 * l'import : on complète la table, rien n'est deviné.
 *
 * Idempotente par jour : un jour déjà importé (session marquée) est ignoré. Un
 * jour présent dans plusieurs CSV est pris dans le plus récent (ordre des noms
 * de fichiers). Sans site visé, ne fait rien.
 *
 *   php artisan inresto:ventes-differees:importer --dry-run
 *   php artisan inresto:ventes-differees:importer [--site=CODE] [--user=EMAIL]
 */
#[Signature('inresto:ventes-differees:importer
    {--site= : Code du site (par défaut : le site dont le nom ou le code contient « Marcory »)}
    {--dossier= : Dossier des CSV (par défaut : database/data/ventes-differees)}
    {--user= : E-mail de l\'auteur des saisies (par défaut : le premier super-admin)}
    {--dry-run : Affiche ce qui serait enregistré, sans rien écrire}')]
#[Description('Enregistre les ventes saisies hors logiciel (CSV de points financiers).')]
class ImporterVentesDifferees extends Command
{
    public const MARQUEUR = 'Saisie différée — ventes du ';

    public const CAISSE = 'Saisie différée';

    public const TABLE = 'Saisie différée';

    public const MODE_ESPECES = 'Espèces';

    public const MODE_HEBERGEMENT = 'Hébergement (prépayé)';

    public const MODE_VIREMENT = 'Virement';

    public const MODE_CARTE = 'Carte bancaire';

    public const MOTIF_FERMETURE = 'Saisie différée : ventes reprises d\'un point financier, caisse non comptée.';

    private const HEURES = ['pdj' => '08:00', 'midi' => '13:00', 'soir' => '20:00'];

    private const BOISSONS = 'Boissons';

    private const PLATS = 'Plats';

    private const ENTREES = 'Entrées';

    private const DESSERTS = 'Desserts';

    private const ACCOMPAGNEMENTS = 'Accompagnements';

    private const PETIT_DEJEUNER = 'Petit-déjeuner';

    /** Ancien produit saisi par erreur : devient la formule classique (sa fiche est celle du petit-déjeuner). */
    public const ANCIEN_PETIT_DEJEUNER = 'Petit-déjeuner INNOPLAZA';

    /**
     * Produits vendus. Créés s'ils n'existent pas (même libellé), jamais modifiés
     * sinon. [catégorie, actif, fiche : matière => quantité par unité vendue].
     * Les génériques (« non précisé ») sont créés inactifs : ils portent
     * l'historique sans encombrer la carte.
     *
     * @var array<string, array{0: string, 1: bool, 2: array<string, float>}>
     */
    public const PRODUITS = [
        'Œuf en folie' => [self::ENTREES, true, []],
        'Escargots africains en persillade' => [self::ENTREES, true, []],
        'Tartare de tomate et œuf poché' => [self::ENTREES, true, []],
        'Entrée du jour' => [self::ENTREES, true, []],

        'Filet de bar' => [self::PLATS, true, []],
        'Filet de bœuf sauce au poivre vert et poivre de Penja' => [self::PLATS, true, []],
        'Burger du Boucher' => [self::PLATS, true, []],
        'Salade César' => [self::PLATS, true, []],
        'Kedjenou de poulet africain' => [self::PLATS, true, []],
        'Plat du jour' => [self::PLATS, true, []],
        'Menu du jour' => [self::PLATS, true, []],
        'Tchep poisson' => [self::PLATS, true, []],
        'Poulet sauté' => [self::PLATS, true, []],

        'Accompagnements sup' => [self::ACCOMPAGNEMENTS, true, []],

        'Nage de fruits' => [self::DESSERTS, true, []],
        'Fruits de saison' => [self::DESSERTS, true, []],
        'Crème brûlée' => [self::DESSERTS, true, []],

        'Formule classique' => [self::PETIT_DEJEUNER, true, []],
        'Formule gourmande' => [self::PETIT_DEJEUNER, true, []],
        'Formule premium' => [self::PETIT_DEJEUNER, true, []],
        'Formule cappuccino + pain au chocolat' => [self::PETIT_DEJEUNER, true, []],
        'Formule thé + croissant' => [self::PETIT_DEJEUNER, true, []],
        'Supplément bacon' => [self::PETIT_DEJEUNER, true, []],
        'Supplément petit-déjeuner' => [self::PETIT_DEJEUNER, true, []],

        'Heineken' => [self::BOISSONS, true, ['Heineken' => 1]],
        'Bock' => [self::BOISSONS, true, ['Bock' => 1]],
        'Guinness' => [self::BOISSONS, true, ['Guinness' => 1]],
        'Coca-Cola' => [self::BOISSONS, true, ['Coca-Cola' => 1]],
        'Schweppes' => [self::BOISSONS, true, ['Schweppes' => 1]],
        'Desperados' => [self::BOISSONS, true, ['Desperados' => 1]],
        'San Pellegrino' => [self::BOISSONS, true, ['San Pellegrino' => 1]],
        'Jus d\'orange (verre)' => [self::BOISSONS, true, []],
        'Jus de passion (verre)' => [self::BOISSONS, true, []],
        'Vodka (verre)' => [self::BOISSONS, true, []],
        'Margarita' => [self::BOISSONS, true, []],
        'Orangina' => [self::BOISSONS, true, ['Orangina' => 1]],
        'San Bitter' => [self::BOISSONS, true, ['St. Bitter' => 1]],
        'Hennessy (verre)' => [self::BOISSONS, true, []],
        'Castel' => [self::BOISSONS, true, ['Castel' => 1]],
        'Tonic' => [self::BOISSONS, true, ['Tonic' => 1]],
        'Soda classique' => [self::BOISSONS, true, []],
        'Chocolat chaud' => [self::BOISSONS, true, []],
        'Eau plate' => [self::BOISSONS, true, ['Kiren plate' => 1]],
        'Eau pétillante' => [self::BOISSONS, true, []],
        'Bissap (verre)' => [self::BOISSONS, true, []],
        'Bissap (bouteille)' => [self::BOISSONS, true, []],
        'Tamarin (verre)' => [self::BOISSONS, true, []],
        'Tamarin fruité' => [self::BOISSONS, true, []],
        'Gingembre (verre)' => [self::BOISSONS, true, []],
        'Jus tropical (verre)' => [self::BOISSONS, true, []],
        'Thé' => [self::BOISSONS, true, []],
        'Thé gingembre' => [self::BOISSONS, true, []],
        'Café' => [self::BOISSONS, true, []],
        'Expresso' => [self::BOISSONS, true, []],
        'Verre de vin Condor' => [self::BOISSONS, true, []],
        'Verre de vin Ardèche' => [self::BOISSONS, true, []],
        'Verre de vin blanc' => [self::BOISSONS, true, []],
        'Verre de champagne' => [self::BOISSONS, true, []],
        'Côte de Bergerac (bouteille)' => [self::BOISSONS, true, []],
        'Martini (verre)' => [self::BOISSONS, true, []],
        // 6 cl sur une bouteille de 75 cl.
        'Martini blanc (verre)' => [self::BOISSONS, true, ['Martini Bianco' => 0.08]],
        'Martini rouge (verre)' => [self::BOISSONS, true, ['Martini Rosso' => 0.08]],
        'Gin Citadelle (verre)' => [self::BOISSONS, true, []],
        'Tamarin alcoolisé' => [self::BOISSONS, true, []],
        // 4 cl sur une bouteille de 70 cl.
        'Jack Daniel\'s (verre)' => [self::BOISSONS, true, ['Whisky Jack Daniel\'s' => 0.057]],
        'Ginger paradise' => [self::BOISSONS, true, []],
        'Cocktail tropical' => [self::BOISSONS, true, []],
        'Mocktail mojito' => [self::BOISSONS, true, []],
        'Mocktail coco passion' => [self::BOISSONS, true, []],
        'Cocktail' => [self::BOISSONS, false, []],
        'Cocktail sans alcool' => [self::BOISSONS, false, []],
        'Mocktail' => [self::BOISSONS, false, []],
        'Vin (bouteille, non précisé)' => [self::BOISSONS, false, []],
        'Verre de vin (non précisé)' => [self::BOISSONS, false, []],
        'Soda premium' => [self::BOISSONS, false, []],
    ];

    /**
     * Libellé du fichier (normalisé : {@see self::cle()}) => composants vendus.
     * Un composant = [produit, prix unitaire imposé ou null (prix du fichier),
     * règlement imposé ou null (celui du fichier)]. Une ligne composée doit
     * retomber exactement sur le prix du fichier.
     *
     * @var array<string, list<array{0: string, 1?: float|null, 2?: string|null}>>
     */
    public const CORRESPONDANCES = [
        'oeuf en folie' => [['Œuf en folie']],
        'saute d escargot' => [['Escargots africains en persillade']],
        'tartare de tomates oeuf poche' => [['Tartare de tomate et œuf poché']],
        'tartare de tomates oeuf' => [['Tartare de tomate et œuf poché']],
        'escargot' => [['Escargots africains en persillade']],
        'entree jour' => [['Entrée du jour']],

        'filet de bar' => [['Filet de bar']],
        'filer de bar' => [['Filet de bar']],
        'filet de boeuf' => [['Filet de bœuf sauce au poivre vert et poivre de Penja']],
        'burger du boucher' => [['Burger du Boucher']],
        'burger' => [['Burger du Boucher']],
        'cesar' => [['Salade César']],
        'cesar d abidjan' => [['Salade César']],
        'salade cesar' => [['Salade César']],
        'le secret du canari' => [['Kedjenou de poulet africain']],
        'secret du canari' => [['Kedjenou de poulet africain']],
        'plat du jour' => [['Plat du jour']],
        'plat du jour lasagne burrata' => [['Plat du jour']],
        'menu jour' => [['Menu du jour']],
        'tchep poisson' => [['Tchep poisson']],
        'poulet saute' => [['Poulet sauté']],
        'kedjenou' => [['Kedjenou de poulet africain']],
        'salade' => [['Salade César']],
        'lasagne' => [['Plat du jour']],

        'frites supplement' => [['Accompagnements sup']],
        'riz en supplement' => [['Accompagnements sup']],
        'suplement' => [['Accompagnements sup']],
        'supplement legumes' => [['Accompagnements sup']],
        'pommes sautees' => [['Accompagnements sup']],

        'nage de fruit' => [['Nage de fruits']],
        'nage de fruits' => [['Nage de fruits']],
        'fruits de saison' => [['Fruits de saison']],
        'creme brulee' => [['Crème brûlée']],

        'formule classique' => [['Formule classique']],
        'formule gourmande' => [['Formule gourmande']],
        'formule premium' => [['Formule premium']],
        'cappucino et pain au chocolat' => [['Formule cappuccino + pain au chocolat']],
        'the croissant' => [['Formule thé + croissant']],
        'sup gourmande' => [['Supplément petit-déjeuner']],
        'formule classique supplement bacon' => [['Formule classique', 5000], ['Supplément bacon', 1000]],
        'formule classique comprise supplement' => [['Formule classique', 5000, ConvertirVentesDifferees::REGLEMENT_COMPRIS], ['Supplément petit-déjeuner', 2500]],
        'formule gourmande eau' => [['Formule gourmande', 7500], ['Eau plate', 3000]],

        'heineken' => [['Heineken']],
        'bock' => [['Bock']],
        'guiness' => [['Guinness']],
        'coca' => [['Coca-Cola']],
        'coca zero' => [['Coca-Cola']],
        'orangina' => [['Orangina']],
        'sanbitter' => [['San Bitter']],
        'verre hennessy' => [['Hennessy (verre)']],
        'schwepps' => [['Schweppes']],
        'desperados' => [['Desperados']],
        'castel' => [['Castel']],
        'tonic' => [['Tonic']],
        'soda classique' => [['Soda classique']],
        'soda ordinaire' => [['Soda classique']],
        'chocolat chaud' => [['Chocolat chaud']],
        'eau' => [['Eau plate']],
        'bouteille eau' => [['Eau plate']],
        'bouteille d eau' => [['Eau plate']],
        'eau plate' => [['Eau plate']],
        'kirene' => [['Eau plate']],
        'kirene premium' => [['Eau plate']],
        'kirene petillante' => [['Eau pétillante']],
        'bouteille kirene' => [['Eau plate']],
        'bouteille eau petillante' => [['Eau pétillante']],
        'bouteille d eau petillante' => [['Eau pétillante']],
        'eau petillante' => [['Eau pétillante']],
        'eau gazeuse' => [['Eau pétillante']],
        'bissap verre' => [['Bissap (verre)']],
        'bissap' => [['Bissap (verre)']],
        'verre de bissap' => [['Bissap (verre)']],
        'jus orange' => [['Jus d\'orange (verre)']],
        'jus de passion' => [['Jus de passion (verre)']],
        'jus passion' => [['Jus de passion (verre)']],
        'verre de passion' => [['Jus de passion (verre)']],
        'sans pellegrino' => [['San Pellegrino']],
        'verre de volka' => [['Vodka (verre)']],
        'margarita' => [['Margarita']],
        'cocktail alcolise' => [['Cocktail']],
        'verre de martini' => [['Martini (verre)']],
        'bissap bouteille' => [['Bissap (bouteille)']],
        'tamarin verre' => [['Tamarin (verre)']],
        'jus de tamarin' => [['Tamarin (verre)']],
        'tamarin fruite' => [['Tamarin fruité']],
        'gimgembre verre' => [['Gingembre (verre)']],
        'jus de gingembre' => [['Gingembre (verre)']],
        'jus tropicale verre' => [['Jus tropical (verre)']],
        'the' => [['Thé']],
        'the gimgembre' => [['Thé gingembre']],
        'cafe' => [['Café']],
        'expresso' => [['Expresso']],
        'verre de vin condor' => [['Verre de vin Condor']],
        'verre de vin ardeche' => [['Verre de vin Ardèche']],
        'verre de vin l ardeche' => [['Verre de vin Ardèche']],
        'verre de vin' => [['Verre de vin (non précisé)']],
        'verre vin blanc' => [['Verre de vin blanc']],
        'verre de vin blc' => [['Verre de vin blanc']],
        'cote de bergerac' => [['Côte de Bergerac (bouteille)']],
        'vin bouteille' => [['Vin (bouteille, non précisé)']],
        'verre de champagne' => [['Verre de champagne']],
        'martini' => [['Martini (verre)']],
        'martini blanc' => [['Martini blanc (verre)']],
        'martini rouge' => [['Martini rouge (verre)']],
        'gin citadelle' => [['Gin Citadelle (verre)']],
        'tamarin alcolise' => [['Tamarin alcoolisé']],
        'jack verre' => [['Jack Daniel\'s (verre)']],
        'tourner de jack' => [['Jack Daniel\'s (verre)']],
        'ginger paradise' => [['Ginger paradise']],
        'cocktail tropical' => [['Cocktail tropical']],
        'mocktail mojito' => [['Mocktail mojito']],
        'mocktail coco passion' => [['Mocktail coco passion']],
        'cocktail' => [['Cocktail']],
        'cocktail sans alcool' => [['Cocktail sans alcool']],
        'mocktail' => [['Mocktail']],
        'soda premium' => [['Soda premium']],
    ];

    /** @var array<string, Produit> */
    private array $produits = [];

    /** @var list<string> */
    private array $crees = [];

    /** Impayés à solder une fois tous les jours enregistrés. @var list<array{commande_id: int, date: string, montant: float}> */
    private array $aSolder = [];

    public function __construct(
        private readonly SessionCaisseService $sessions,
        private readonly CommandeClientService $commandes,
        private readonly PaiementService $paiements,
        private readonly FicheTechniqueService $fiches,
        private readonly CorrectionVenteService $corrections,
    ) {
        parent::__construct();
    }

    /**
     * Clé de correspondance d'un libellé : sans accents, casse ni ponctuation.
     */
    public static function cle(string $libelle): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($libelle))));
    }

    public function handle(): int
    {
        $site = $this->site();

        if ($site === null) {
            return $this->option('site') ? self::FAILURE : self::SUCCESS;
        }

        try {
            $user = $this->auteur();
            $pointDeVente = $this->pointDeVente($site);
            $jours = $this->lireJours();
            $this->valider($jours);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $caisse = Caisse::query()->where('point_de_vente_id', $pointDeVente->id)->where('libelle', self::CAISSE)->first();
        $dejaImportes = $caisse === null ? [] : SessionCaisse::query()
            ->where('caisse_id', $caisse->id)
            ->where('notes', 'like', self::MARQUEUR.'%')
            ->pluck('notes')
            ->map(fn (string $notes): string => Str::after($notes, self::MARQUEUR))
            ->all();

        $aImporter = array_diff_key($jours, array_flip($dejaImportes));

        if ($aImporter === []) {
            $this->info('Aucun nouveau jour à importer ('.count($jours).' déjà enregistré(s)).');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        DB::beginTransaction();

        try {
            $rapport = $this->enregistrer($aImporter, $pointDeVente, $user);
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            Carbon::setTestNow();
        }

        $dryRun ? DB::rollBack() : DB::commit();

        $this->afficher($rapport, $site, $dryRun, count($jours) - count($aImporter));

        return self::SUCCESS;
    }

    /**
     * Lignes des CSV, regroupées par jour. Un jour présent dans plusieurs
     * fichiers est pris dans le dernier (export le plus récent).
     *
     * @return array<string, list<array<string, string>>>
     *
     * @throws RuntimeException
     */
    private function lireJours(): array
    {
        $dossier = $this->option('dossier') ?: database_path('data/ventes-differees');
        $fichiers = File::glob(rtrim($dossier, '/').'/*.csv');
        sort($fichiers);

        if ($fichiers === []) {
            throw new RuntimeException("Aucun CSV dans « {$dossier} ».");
        }

        $jours = [];

        foreach ($fichiers as $fichier) {
            $parJour = [];

            foreach ($this->lireCsv($fichier) as $ligne) {
                $parJour[$ligne['date']][] = $ligne;
            }

            foreach ($parJour as $date => $lignes) {
                if (isset($jours[$date])) {
                    $this->warn("{$date} présent dans plusieurs fichiers : pris dans ".basename($fichier).'.');
                }

                $jours[$date] = $lignes;
            }
        }

        ksort($jours);

        return $jours;
    }

    /**
     * @return list<array<string, string>>
     *
     * @throws RuntimeException
     */
    private function lireCsv(string $fichier): array
    {
        $flux = fopen($fichier, 'r');
        $entetes = fgetcsv($flux, null, ';', '"', '');

        if ($entetes !== ConvertirVentesDifferees::ENTETES) {
            fclose($flux);

            throw new RuntimeException(basename($fichier).' : en-têtes attendus '.implode(';', ConvertirVentesDifferees::ENTETES).'.');
        }

        $lignes = [];

        while (($valeurs = fgetcsv($flux, null, ';', '"', '')) !== false) {
            if ($valeurs === [null]) {
                continue;
            }

            $lignes[] = array_combine($entetes, array_map('trim', $valeurs)) + ['fichier' => basename($fichier)];
        }

        fclose($flux);

        return $lignes;
    }

    /**
     * Tout est vérifié avant la moindre écriture : un fichier incohérent
     * n'importe rien.
     *
     * @param  array<string, list<array<string, string>>>  $jours
     *
     * @throws RuntimeException
     */
    private function valider(array $jours): void
    {
        $erreurs = [];
        $inconnus = [];

        foreach ($jours as $date => $lignes) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $erreurs[] = "date « {$date} » invalide";
            }

            foreach ($lignes as $ligne) {
                $ou = "{$ligne['fichier']} ligne {$ligne['ligne_source']} ({$ligne['libelle']})";
                $composants = self::CORRESPONDANCES[self::cle($ligne['libelle'])] ?? null;

                if ($composants === null) {
                    $inconnus[self::cle($ligne['libelle'])] = $ligne['libelle'];

                    continue;
                }

                if (! in_array($ligne['service'], ConvertirVentesDifferees::SERVICES, true)) {
                    $erreurs[] = "{$ou} : service « {$ligne['service']} » inconnu";
                }

                $payeLe = $this->dateDeReglement($ligne['reglement']);

                if ($payeLe !== null && ($payeLe <= $date || ! isset($jours[$payeLe]))) {
                    $erreurs[] = "{$ou} : réglé le « {$payeLe} », qui n'est pas un jour importé postérieur à la vente";
                }

                if ($payeLe === null && ! in_array($ligne['reglement'], [
                    ConvertirVentesDifferees::REGLEMENT_PAYE,
                    ConvertirVentesDifferees::REGLEMENT_COMPRIS,
                    ConvertirVentesDifferees::REGLEMENT_IMPAYE,
                    ConvertirVentesDifferees::REGLEMENT_VIREMENT,
                    ConvertirVentesDifferees::REGLEMENT_CARTE,
                ], true)) {
                    $erreurs[] = "{$ou} : règlement « {$ligne['reglement']} » inconnu";
                }

                $quantite = (float) $ligne['quantite'];

                if ($quantite <= 0 || floor($quantite) !== $quantite) {
                    $erreurs[] = "{$ou} : quantité « {$ligne['quantite']} » non entière";
                }

                if ((float) $ligne['prix_unitaire'] <= 0) {
                    $erreurs[] = "{$ou} : prix « {$ligne['prix_unitaire']} » invalide";
                }

                if (count($composants) > 1) {
                    $somme = array_sum(array_map(fn (array $c): float => (float) ($c[1] ?? 0), $composants));

                    if (abs($somme - (float) $ligne['prix_unitaire']) > 0.001) {
                        $erreurs[] = "{$ou} : le prix {$ligne['prix_unitaire']} ne correspond pas à la décomposition ({$somme})";
                    }
                }
            }
        }

        if ($inconnus !== []) {
            $erreurs[] = 'libellé(s) sans correspondance, à ajouter dans '.self::class.'::CORRESPONDANCES : '
                .implode(', ', array_map(fn (string $libelle, string $cle): string => "« {$libelle} » ('{$cle}')", $inconnus, array_keys($inconnus)));
        }

        if ($erreurs !== []) {
            throw new RuntimeException("Rien n'a été importé :\n - ".implode("\n - ", $erreurs));
        }
    }

    /**
     * @param  array<string, list<array<string, string>>>  $jours
     * @return list<list<string>>
     */
    private function enregistrer(array $jours, PointDeVente $pointDeVente, User $user): array
    {
        $this->preparerProduits($user);

        $especes = $this->mode(self::MODE_ESPECES, true);
        $hebergement = $this->mode(self::MODE_HEBERGEMENT, false);
        $modes = [
            ConvertirVentesDifferees::REGLEMENT_PAYE => $especes->id,
            ConvertirVentesDifferees::REGLEMENT_COMPRIS => $hebergement->id,
        ];

        // Créés seulement si un fichier s'en sert.
        $reglements = collect($jours)->flatten(1)->pluck('reglement');

        foreach ([ConvertirVentesDifferees::REGLEMENT_VIREMENT => self::MODE_VIREMENT, ConvertirVentesDifferees::REGLEMENT_CARTE => self::MODE_CARTE] as $reglement => $libelle) {
            if ($reglements->contains($reglement)) {
                $modes[$reglement] = $this->mode($libelle, false)->id;
            }
        }

        $caisse = Caisse::query()->firstOrCreate(
            ['point_de_vente_id' => $pointDeVente->id, 'libelle' => self::CAISSE],
            ['statut' => Statut::Inactif->value],
        );

        $table = TableSalle::query()->firstOrCreate(
            ['point_de_vente_id' => $pointDeVente->id, 'numero' => self::TABLE],
            ['capacite' => 1, 'archivee_le' => now()],
        );

        $rapport = [];

        foreach ($jours as $date => $lignes) {
            $rapport[] = $this->enregistrerJour($date, $lignes, $caisse, $table, $modes, $user);
        }

        foreach ($this->aSolder as $impaye) {
            $session = SessionCaisse::query()->where('caisse_id', $caisse->id)->where('notes', self::MARQUEUR.$impaye['date'])->firstOrFail();

            $this->corrections->reglerImpaye(CommandeClient::query()->findOrFail($impaye['commande_id']), [
                'mode_de_paiement_id' => $especes->id,
                'montant' => $impaye['montant'],
                'session_caisse_id' => $session->id,
            ], $user->id);
        }

        return $rapport;
    }

    /**
     * @param  list<array<string, string>>  $lignes
     * @param  array<string, int>  $modes
     * @return list<string>
     */
    private function enregistrerJour(string $date, array $lignes, Caisse $caisse, TableSalle $table, array $modes, User $user): array
    {
        Carbon::setTestNow(Carbon::parse("{$date} 06:00"));
        $session = $this->sessions->ouvrir(['caisse_id' => $caisse->id, 'fonds_initial' => 0], $user->id);
        $session->notes = self::MARQUEUR.$date;
        $session->save();

        $notes = collect($lignes)
            ->groupBy(fn (array $l): string => $l['service'].'|'.str_pad($l['note'], 4, '0', STR_PAD_LEFT))
            ->sortBy(fn ($groupe, string $cle): string => array_search(Str::before($cle, '|'), ConvertirVentesDifferees::SERVICES, true).$cle);

        $totaux = [];
        $rangs = [];

        foreach ($notes as $groupe) {
            $premiere = $groupe->first();
            $rang = $rangs[$premiere['service']] = ($rangs[$premiere['service']] ?? -1) + 1;
            // Deux minutes entre deux notes d'un même service : l'ordre du fichier est conservé.
            Carbon::setTestNow(Carbon::parse("{$date} ".self::HEURES[$premiere['service']])->addMinutes(2 * $rang));

            foreach ($this->enregistrerNote($premiere, $groupe->all(), $session, $table, $modes, $user) as $reglement => $montant) {
                $totaux[$reglement] = ($totaux[$reglement] ?? 0.0) + $montant;
            }
        }

        Carbon::setTestNow(Carbon::parse("{$date} 23:30"));
        $this->sessions->fermer($session->fresh(), ['forcer' => true, 'motif_forcage' => self::MOTIF_FERMETURE, 'laisser_impayes' => true], $user->id);

        $format = fn (float $v): string => number_format($v, 0, ',', ' ');

        return [
            $date,
            (string) $notes->count(),
            (string) count($lignes),
            $format(array_sum($totaux)),
            $format($totaux[ConvertirVentesDifferees::REGLEMENT_PAYE] ?? 0.0),
            $format(($totaux[ConvertirVentesDifferees::REGLEMENT_VIREMENT] ?? 0.0) + ($totaux[ConvertirVentesDifferees::REGLEMENT_CARTE] ?? 0.0)),
            $format($totaux[ConvertirVentesDifferees::REGLEMENT_COMPRIS] ?? 0.0),
            $format(collect($totaux)->filter(fn (float $_m, string $reglement): bool => $this->dateDeReglement($reglement) !== null)->sum()),
            $format($totaux[ConvertirVentesDifferees::REGLEMENT_IMPAYE] ?? 0.0),
        ];
    }

    /**
     * Une note : lignes au prix du fichier, service (déstockage daté du jour),
     * paiements par règlement, encaissement.
     *
     * @param  array<string, string>  $entete
     * @param  list<array<string, string>>  $lignes
     * @param  array<string, int>  $modes
     * @return array<string, float> montant par règlement
     */
    private function enregistrerNote(array $entete, array $lignes, SessionCaisse $session, TableSalle $table, array $modes, User $user): array
    {
        $logement = preg_match('/^\s*(\d?[AB]\d?)\b/i', $entete['client'], $m) ? Str::upper($m[1]) : null;

        $commande = new CommandeClient([
            'table_id' => $table->id,
            'table_numero' => $table->numero,
            'session_caisse_id' => $session->id,
            'appartement_nom' => $logement,
            'appartement_a_verifier' => $logement !== null,
            'notes' => "{$entete['client']} — saisie différée ({$entete['fichier']}, ligne {$entete['ligne_source']})",
        ]);
        $commande->user_id = $user->id;
        $commande->date_heure = now();
        $commande->save();

        $parReglement = [];

        foreach ($lignes as $ligne) {
            foreach (self::CORRESPONDANCES[self::cle($ligne['libelle'])] as $composant) {
                $quantite = (int) $ligne['quantite'];
                $prix = (float) ($composant[1] ?? $ligne['prix_unitaire']);
                $reglement = $composant[2] ?? $ligne['reglement'];

                $ligneCommande = new LigneCommandeClient([
                    'produit_id' => $this->produits[$composant[0]]->id,
                    'quantite' => $quantite,
                    'prix_unitaire' => $prix,
                    'commentaire' => $ligne['libelle'],
                    'statut' => Statut::Actif->value,
                ]);
                $ligneCommande->envoyee_le = now();
                $commande->lignes()->save($ligneCommande);

                $parReglement[$reglement] = ($parReglement[$reglement] ?? 0) + $quantite * $prix;
            }
        }

        $commande->montant_total = round(array_sum($parReglement), 2);
        $commande->save();

        $this->commandes->servir($commande, $user->id);

        // La colonne est remplie par la base (CURRENT_TIMESTAMP) : on la cale
        // sur l'heure de la vente, sinon le stock daterait les sorties d'aujourd'hui.
        MouvementStock::query()
            ->where('reference_type', (new LigneCommandeClient)->getMorphClass())
            ->whereIn('reference_id', $commande->lignes()->pluck('id'))
            ->update(['date_mouvement' => now(), 'created_at' => now()]);

        $du = 0.0;

        foreach ($parReglement as $reglement => $montant) {
            $payeLe = $this->dateDeReglement($reglement);

            if ($payeLe !== null || $reglement === ConvertirVentesDifferees::REGLEMENT_IMPAYE) {
                $du += $montant;

                if ($payeLe !== null) {
                    $this->aSolder[] = ['commande_id' => $commande->id, 'date' => $payeLe, 'montant' => $montant];
                }

                continue;
            }

            $this->paiements->ajouter($commande->fresh(), ['mode_de_paiement_id' => $modes[$reglement], 'montant' => $montant], $user->id);
        }

        if ($du === 0.0) {
            $this->commandes->encaisser($commande->fresh(), $user->id);
        }

        return $parReglement;
    }

    /** Date d'un règlement « paye_le:DATE », null pour les autres. */
    private function dateDeReglement(string $reglement): ?string
    {
        return str_starts_with($reglement, ConvertirVentesDifferees::REGLEMENT_PAYE_LE)
            ? Str::after($reglement, ConvertirVentesDifferees::REGLEMENT_PAYE_LE)
            : null;
    }

    /**
     * Charge les produits utilisés, crée les manquants (et leur fiche quand la
     * matière est connue). L'ancien « Petit-déjeuner INNOPLAZA » devient la
     * formule classique, sa fiche avec lui.
     */
    private function preparerProduits(User $user): void
    {
        $utilises = collect(self::CORRESPONDANCES)->flatten(1)->pluck(0)->unique();

        if (! Produit::query()->where('libelle', 'Formule classique')->exists()) {
            $ancien = Produit::query()->where('libelle', self::ANCIEN_PETIT_DEJEUNER)->first();

            if ($ancien !== null) {
                $ancien->update(['libelle' => 'Formule classique', 'categorie_id' => $this->categorie(self::PETIT_DEJEUNER)->id]);
                $this->crees[] = 'Formule classique (ex « '.self::ANCIEN_PETIT_DEJEUNER.' », fiche conservée)';
            }
        }

        foreach ($utilises as $libelle) {
            [$categorie, $actif, $fiche] = self::PRODUITS[$libelle];
            $produit = Produit::query()->where('libelle', $libelle)->first();

            if ($produit === null) {
                $produit = Produit::query()->create([
                    'libelle' => $libelle,
                    'categorie_id' => $this->categorie($categorie)->id,
                    'statut' => $actif ? Statut::Actif->value : Statut::Inactif->value,
                ]);
                $this->crees[] = $libelle.$this->creerFiche($produit, $fiche, $user);
            }

            $this->produits[$libelle] = $produit;
        }
    }

    /**
     * @param  array<string, float>  $composition
     */
    private function creerFiche(Produit $produit, array $composition, User $user): string
    {
        if ($composition === [] || FicheTechnique::query()->where('produit_id', $produit->id)->where('statut', StatutFicheTechnique::Active->value)->exists()) {
            return '';
        }

        $lignes = [];

        foreach ($composition as $matiere => $quantite) {
            $id = MatierePremiere::query()->where('libelle', $matiere)->value('id');

            if ($id === null) {
                return " (sans fiche : matière « {$matiere} » absente)";
            }

            $lignes[] = ['matiere_premiere_id' => $id, 'quantite' => $quantite];
        }

        $this->fiches->creer(['produit_id' => $produit->id, 'lignes_matieres' => $lignes], $user->id);

        return ' (fiche : '.collect($composition)->map(fn (float $q, string $m): string => "{$q} {$m}")->join(', ').')';
    }

    private function categorie(string $libelle): CategorieProduit
    {
        return CategorieProduit::query()->firstOrCreate(
            ['libelle' => $libelle],
            ['ordre' => (int) CategorieProduit::query()->max('ordre') + 1],
        );
    }

    private function mode(string $libelle, bool $enCaisse): ModeDePaiement
    {
        return ModeDePaiement::query()->firstOrCreate(
            ['libelle' => $libelle],
            [
                'compte_en_caisse' => $enCaisse,
                'exige_appartement' => $libelle === self::MODE_HEBERGEMENT,
                'ordre' => (int) ModeDePaiement::query()->max('ordre') + 1],
        );
    }

    /**
     * @throws RuntimeException
     */
    private function auteur(): User
    {
        $email = $this->option('user');

        $user = $email
            ? User::query()->where('email', $email)->first()
            : User::query()->whereHas('roles', fn ($q) => $q->where('name', Role::SUPER_ADMIN))->orderBy('created_at')->first();

        return $user ?? throw new RuntimeException($email ? "Aucun utilisateur « {$email} »." : 'Aucun super-admin : préciser --user=EMAIL.');
    }

    /**
     * @throws RuntimeException
     */
    private function pointDeVente(Site $site): PointDeVente
    {
        $pointsDeVente = $site->pointsDeVente()->get();

        if ($pointsDeVente->count() !== 1) {
            throw new RuntimeException("Le site « {$site->nom} » a {$pointsDeVente->count()} point(s) de vente : un seul est géré par l'import.");
        }

        return $pointsDeVente->first();
    }

    /**
     * Le site visé : celui de --site, sinon l'unique site dont le nom ou le code
     * contient « Marcory ». Null (avec un message) si aucun ne convient.
     */
    private function site(): ?Site
    {
        $code = $this->option('site');

        if ($code) {
            $site = Site::query()->where('code', $code)->first();

            if ($site === null) {
                $this->error("Aucun site de code « {$code} ».");
            }

            return $site;
        }

        $sites = Site::query()
            ->where(fn ($query) => $query->whereLike('nom', '%marcory%')->orWhereLike('code', '%marcory%'))
            ->get();

        if ($sites->count() === 1) {
            return $sites->first();
        }

        $this->warn($sites->isEmpty()
            ? 'Aucun site « Marcory » sur cette instance : ventes différées non importées. Préciser --site=CODE pour le viser.'
            : 'Plusieurs sites « Marcory » ('.$sites->pluck('code')->join(', ').') : préciser --site=CODE.');

        return null;
    }

    /**
     * @param  list<list<string>>  $rapport
     */
    private function afficher(array $rapport, Site $site, bool $dryRun, int $ignores): void
    {
        $this->table(['Date', 'Notes', 'Lignes', 'Total', 'Espèces', 'Virement/carte', 'Hébergement', 'Réglé plus tard', 'Impayé'], $rapport);

        if ($this->crees !== []) {
            $this->line('Produits '.($dryRun ? 'à créer' : 'créés').' :');
            $this->line(collect($this->crees)->map(fn (string $p): string => "  - {$p}")->join("\n"));
        }

        $bilan = count($rapport)." jour(s) pour « {$site->nom} »".($ignores > 0 ? ", {$ignores} déjà importé(s) ignoré(s)" : '').'.';

        $dryRun
            ? $this->warn("Simulation, rien n'a été enregistré : {$bilan}")
            : $this->info("Ventes différées enregistrées : {$bilan}");
    }
}
