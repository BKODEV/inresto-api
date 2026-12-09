<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MouvementType;
use App\Models\CategorieMatierePremiere;
use App\Models\MatierePremiere;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\UniteDeMesure;
use App\Services\StockService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Stock d'ouverture d'INNOPLAZA Marcory, d'après l'inventaire physique du
 * 04/12/2026 (« Inventaire IP Marcory novembre 2026.xlsx », 134 articles,
 * 1 065 964,58 FCFA).
 *
 * Le site a ouvert le 05/11 avec un stock compté à 0 et aucune réception n'a été
 * saisie : un inventaire classique poserait les quantités avec un PMP nul. Le
 * comptage est donc enregistré comme ENTRÉES valorisées aux prix d'achat du
 * fichier, ce qui fixe le PMP de chaque matière.
 *
 * Les quantités sont exprimées dans l'unité de stockage de la matière : quand le
 * fichier compte en paquets, plaquettes ou boîtes et donne le poids total, c'est
 * ce poids qui est retenu ; sans poids, l'article est suivi à la pièce (une pièce
 * = un paquet, une bouteille…). La valeur de chaque ligne est celle du fichier,
 * le prix unitaire s'en déduit.
 *
 * Hypothèses à connaître : un litre de crème fraîche ou de ketchup compte pour un
 * kilo ; un sachet de riz noir pèse 500 g ; le citron est du citron vert ; le gros
 * sel rejoint « Sel », les deux huiles de friture « Huile végétale ».
 *
 * Idempotente : tourne à chaque déploiement, mais n'écrit qu'une fois par site
 * (les mouvements portent la note {@see self::NOTE}). Sans site Marcory sur
 * l'instance, elle ne fait rien.
 *
 *   php artisan inresto:stock-ouverture-marcory --dry-run
 *   php artisan inresto:stock-ouverture-marcory [--site=CODE]
 */
#[Signature('inresto:stock-ouverture-marcory
    {--site= : Code du site (par défaut : le site dont le nom ou le code contient « Marcory »)}
    {--dry-run : Affiche ce qui serait enregistré, sans rien écrire}')]
#[Description('Enregistre le stock d\'ouverture d\'INNOPLAZA Marcory (inventaire du 04/12/2026).')]
class StockOuvertureMarcory extends Command
{
    public const NOTE = 'Stock d\'ouverture — inventaire IP Marcory du 04/12/2026';

    public const VALEUR_ATTENDUE = 1065964.577;

    private const VIANDES = 'Viandes & Volailles';

    private const MER = 'Produits de la mer';

    private const LEGUMES = 'Fruits & Légumes';

    private const CREMERIE = 'Crèmerie';

    private const EPICERIE = 'Épicerie';

    private const BOISSONS = 'Boissons';

    private const SPIRITUEUX = 'Spiritueux & sirops';

    private const HYGIENE = 'Hygiène & consommables';

    private const LIBELLES_UNITES = ['kg' => 'Kilogramme', 'L' => 'Litre', 'pce' => 'Pièce'];

    /**
     * N° du fichier => [désignation du fichier, matière, catégorie si elle est à
     * créer, unité de stockage, quantité dans cette unité, valeur en FCFA].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string, 4: float|int, 5: float|int}>
     */
    public const LIGNES = [
        1 => ['Viande tranche grasse', 'Viande tranche grasse', self::VIANDES, 'kg', 1, 7750],
        2 => ['Jarret de bœuf', 'Jarret de bœuf', self::VIANDES, 'kg', 3, 14850],
        3 => ['Filet de bœuf', 'Filet de bœuf', self::VIANDES, 'kg', 2.491, 60561.192],
        4 => ['Entrecôte', 'Entrecôte', self::VIANDES, 'kg', 0.231, 1886.115],
        5 => ['Escargots', 'Escargots (chair précuite)', self::VIANDES, 'kg', 0.43, 4945],
        6 => ['Bacon', 'Bacon', self::VIANDES, 'kg', 0.181, 1357.5],
        7 => ['Viande hachée', 'Bœuf haché', self::VIANDES, 'kg', 2.23, 15498.5],
        8 => ['Blanc de poulet', 'Blanc de poulet', self::VIANDES, 'kg', 1.1, 7645],
        9 => ['Kedjenou de poulet', 'Kedjenou de poulet (portion)', self::VIANDES, 'pce', 3, 11250],

        10 => ['Mâchoiron', 'Mâchoiron', self::MER, 'kg', 2.5, 10500],
        11 => ['Sole', 'Sole', self::MER, 'kg', 3.5, 19600],
        12 => ['Filet de bar', 'Filet de bar', self::MER, 'kg', 4, 16800],
        13 => ['Capitaine', 'Capitaine', self::MER, 'kg', 1.312, 5116.8],
        14 => ['Filet de thon', 'Filet de thon', self::MER, 'kg', 1.12, 3584],
        15 => ['Sardines', 'Sardines', self::MER, 'kg', 1.22, 2281.4],
        16 => ['Crevettes', 'Crevettes', self::MER, 'kg', 1.8, 12690],

        17 => ['Pomme de terre', 'Pomme de terre', self::LEGUMES, 'kg', 10, 8000],
        18 => ['Patate douce', 'Patate douce', self::LEGUMES, 'kg', 10, 9200],
        19 => ['Oignon', 'Oignon', self::LEGUMES, 'kg', 5, 2750],
        20 => ['Ail', 'Ail', self::LEGUMES, 'kg', 3, 2340],
        21 => ['Citron', 'Citron vert', self::LEGUMES, 'kg', 2, 1640],
        22 => ['Aubergine violette', 'Aubergine', self::LEGUMES, 'kg', 3, 2370],
        23 => ['Aubergine africaine', 'Aubergine africaine', self::LEGUMES, 'kg', 2, 1080],
        24 => ['Courgette', 'Courgette', self::LEGUMES, 'kg', 1, 1500],
        25 => ['Carotte (lot 1)', 'Carotte', self::LEGUMES, 'kg', 2, 2600],
        26 => ['Carotte (lot 2)', 'Carotte', self::LEGUMES, 'kg', 4, 4992],
        27 => ['Pastèque', 'Pastèque', self::LEGUMES, 'kg', 2.7, 3375],
        28 => ['Ananas', 'Ananas', self::LEGUMES, 'pce', 5, 1250],
        29 => ['Fruit de la passion', 'Fruit de la passion', self::LEGUMES, 'kg', 2, 3700],
        30 => ['Banane', 'Banane', self::LEGUMES, 'kg', 4, 840],
        31 => ['Pomme', 'Pomme', self::LEGUMES, 'kg', 3, 4350],
        32 => ['Orange locale', 'Orange locale', self::LEGUMES, 'kg', 10, 5500],
        33 => ['Orange importée', 'Orange importée', self::LEGUMES, 'kg', 4, 5000],

        34 => ['Œufs', 'Œufs', self::CREMERIE, 'pce', 45, 4500],
        // 13 plaquettes = 2,6 kg.
        35 => ['Beurre', 'Beurre doux', self::CREMERIE, 'kg', 2.6, 21762],
        36 => ['Micro beurre', 'Beurre doux (micro-portion)', self::CREMERIE, 'pce', 37, 3700],
        37 => ['Fromage à l\'oignon', 'Fromage à l\'oignon', self::CREMERIE, 'kg', 0.4, 10900],
        38 => ['Cheddar', 'Cheddar', self::CREMERIE, 'kg', 1.033, 20556.7],
        39 => ['Fromage burger', 'Fromage burger', self::CREMERIE, 'kg', 0.2, 1950],
        40 => ['Emmental', 'Emmental', self::CREMERIE, 'kg', 0.4, 2960],
        41 => ['Parmesan', 'Parmesan', self::CREMERIE, 'kg', 0.17, 3385.55],
        // 4 × 300 g.
        42 => ['Mozzarella', 'Mozzarella', self::CREMERIE, 'kg', 1.2, 13388],
        43 => ['Burrata', 'Burrata', self::CREMERIE, 'pce', 4, 10000],
        // 4 L comptés pour 4 kg (matière suivie au kilo).
        44 => ['Crème fraîche', 'Crème fraîche entière', self::CREMERIE, 'kg', 4, 15200],
        // 2 boîtes = 960 g.
        45 => ['Glace vanille', 'Glace vanille', self::CREMERIE, 'kg', 0.96, 7920],
        46 => ['Mascarpone', 'Mascarpone (pot)', self::CREMERIE, 'pce', 1, 5540],

        47 => ['Pain burger', 'Pain burger brioché', self::EPICERIE, 'pce', 6, 3000],
        48 => ['Champignons surgelés', 'Champignons de Paris surgelés', self::LEGUMES, 'kg', 2.233, 6475.7],
        49 => ['Alloco surgelé', 'Alloco surgelé', self::LEGUMES, 'kg', 2.322, 2809.62],
        50 => ['Pâte filo', 'Pâte filo', self::EPICERIE, 'kg', 0.75, 4000],
        51 => ['Pâte feuilletée', 'Pâte feuilletée', self::EPICERIE, 'kg', 0.23, 1500],
        52 => ['Feuilles de brick', 'Feuilles de brick', self::EPICERIE, 'kg', 0.35, 2000],

        // 2 sachets, poids non noté : 500 g le sachet.
        53 => ['Riz noir', 'Riz noir', self::EPICERIE, 'kg', 1, 2600],
        54 => ['Huile (bidons)', 'Huile végétale', self::EPICERIE, 'L', 37, 40700],
        55 => ['Huile de tournesol', 'Huile végétale', self::EPICERIE, 'L', 2, 4600],
        56 => ['Huile d\'olive', 'Huile d’olive', self::EPICERIE, 'L', 1.5, 9082.5],
        57 => ['Thon en boîte', 'Thon en boîte', self::EPICERIE, 'pce', 6, 9000],
        58 => ['Concentré de tomate', 'Concentré de tomate', self::EPICERIE, 'kg', 3, 7500],
        59 => ['Sucre roux', 'Sucre roux', self::EPICERIE, 'kg', 5, 4125],
        60 => ['Sucre blanc', 'Sucre', self::EPICERIE, 'kg', 1, 875],
        61 => ['Sucre glace', 'Sucre glace', self::EPICERIE, 'kg', 0.5, 750],
        62 => ['Sucre vanillé', 'Sucre vanillé (sachet)', self::EPICERIE, 'pce', 100, 3900],
        63 => ['Levure chimique', 'Levure chimique (sachet)', self::EPICERIE, 'pce', 40, 1560],
        64 => ['Farine', 'Farine de blé', self::EPICERIE, 'kg', 1, 900],
        // 2,5 boîtes de 400 g.
        65 => ['Maïzena', 'Maïzena', self::EPICERIE, 'kg', 1, 6375],
        66 => ['Lait en poudre Bonnet Rouge', 'Lait en poudre', self::CREMERIE, 'kg', 1.4, 14320],
        67 => ['Lasagnes', 'Lasagnes (paquet)', self::EPICERIE, 'pce', 2, 3790],
        68 => ['Tagliatelles', 'Tagliatelles (paquet)', self::EPICERIE, 'pce', 2, 4900],
        69 => ['Rigatoni', 'Rigatoni (paquet)', self::EPICERIE, 'pce', 1, 2420],
        70 => ['Fettuccine', 'Fettuccine (paquet)', self::EPICERIE, 'pce', 4, 10320],
        71 => ['Vermicelles de riz', 'Vermicelles de riz', self::EPICERIE, 'kg', 1.5, 6330],
        72 => ['Galettes de riz', 'Galettes de riz (paquet)', self::EPICERIE, 'pce', 1, 1650],
        73 => ['Panko', 'Chapelure panko', self::EPICERIE, 'kg', 0.6, 4110],
        74 => ['Chapelure', 'Chapelure', self::EPICERIE, 'kg', 0.25, 315],
        75 => ['Granola', 'Granola', self::EPICERIE, 'kg', 0.3, 570],
        76 => ['Biscuits boudoirs', 'Biscuits boudoirs', self::EPICERIE, 'kg', 0.35, 4830],
        77 => ['Noix de cajou', 'Noix de cajou', self::EPICERIE, 'kg', 0.5, 1600],
        78 => ['Amandes effilées', 'Amandes effilées', self::EPICERIE, 'kg', 0.125, 3525],
        79 => ['Gros sel', 'Sel', self::EPICERIE, 'kg', 4.5, 2925],
        80 => ['Épices bouillons', 'Épices bouillons', self::EPICERIE, 'kg', 1.5, 4800],
        // 2 bouteilles = 700 g, comptés pour 0,7 L (matière suivie au litre).
        81 => ['Ketchup', 'Ketchup', self::EPICERIE, 'L', 0.7, 1840],
        82 => ['Sauce barbecue', 'Sauce barbecue (bouteille)', self::EPICERIE, 'pce', 2, 2400],
        83 => ['Moutarde', 'Moutarde', self::EPICERIE, 'kg', 5, 27100],
        84 => ['Vinaigre de vin rouge', 'Vinaigre', self::EPICERIE, 'L', 1.5, 2985],
        85 => ['Sauce poisson', 'Sauce poisson', self::EPICERIE, 'L', 0.5, 945],
        86 => ['Asperges blanches', 'Asperges blanches', self::EPICERIE, 'kg', 0.44, 3960],
        87 => ['Cornichons', 'Cornichons', self::EPICERIE, 'kg', 0.18, 1835],

        88 => ['San Pellegrino', 'San Pellegrino', self::BOISSONS, 'pce', 12, 16080],
        89 => ['Perrier', 'Perrier', self::BOISSONS, 'pce', 12, 15840],
        90 => ['Kiren plate', 'Kiren plate', self::BOISSONS, 'pce', 12, 15600],
        91 => ['Kiren pétillante', 'Kiren pétillante', self::BOISSONS, 'pce', 30, 39000],
        92 => ['Orangina', 'Orangina', self::BOISSONS, 'pce', 5, 3700],
        93 => ['Fanta', 'Fanta', self::BOISSONS, 'pce', 5, 3100],
        94 => ['Sprite', 'Sprite', self::BOISSONS, 'pce', 4, 2200],
        95 => ['Coca-Cola', 'Coca-Cola', self::BOISSONS, 'pce', 3, 1650],
        96 => ['Youki Cocktail', 'Youki Cocktail', self::BOISSONS, 'pce', 2, 1000],
        97 => ['Youki Soda', 'Youki Soda', self::BOISSONS, 'pce', 4, 2440],
        98 => ['Youki Moka', 'Youki Moka', self::BOISSONS, 'pce', 1, 500],
        99 => ['Youki Orange', 'Youki Orange', self::BOISSONS, 'pce', 1, 500],
        100 => ['Ivoirio', 'Ivoirio', self::BOISSONS, 'pce', 9, 5922],
        101 => ['Schweppes', 'Schweppes', self::BOISSONS, 'pce', 8, 5296],
        102 => ['Tonic', 'Tonic', self::BOISSONS, 'pce', 5, 4455],
        103 => ['Eau premium', 'Eau premium', self::BOISSONS, 'pce', 5, 6500],
        104 => ['Heineken', 'Heineken', self::BOISSONS, 'pce', 6, 3780],
        105 => ['Desperados', 'Desperados', self::BOISSONS, 'pce', 9, 5670],
        106 => ['Castel', 'Castel', self::BOISSONS, 'pce', 34, 26724],
        107 => ['Beaufort', 'Beaufort', self::BOISSONS, 'pce', 33, 26070],
        108 => ['Bavaria', 'Bavaria', self::BOISSONS, 'pce', 5, 4950],
        109 => ['Guinness', 'Guinness', self::BOISSONS, 'pce', 7, 5950],
        110 => ['St. Bitter', 'St. Bitter', self::BOISSONS, 'pce', 12, 20196],
        111 => ['Bock', 'Bock', self::BOISSONS, 'pce', 1, 620],

        112 => ['Sirop de citron', 'Sirop de citron', self::SPIRITUEUX, 'pce', 1, 4525],
        113 => ['Sirop de grenadine', 'Sirop de grenadine', self::SPIRITUEUX, 'pce', 1, 3370],
        114 => ['Sirop de passion', 'Sirop de passion', self::SPIRITUEUX, 'pce', 1, 7920],
        115 => ['Sirop de fraise', 'Sirop de fraise', self::SPIRITUEUX, 'pce', 1, 5105],
        116 => ['Sirop de menthe', 'Sirop de menthe', self::SPIRITUEUX, 'pce', 1, 3640],
        117 => ['Gin', 'Gin', self::SPIRITUEUX, 'pce', 1, 2855],
        118 => ['Rhum', 'Rhum', self::SPIRITUEUX, 'pce', 1, 3155],
        119 => ['Triple sec', 'Triple sec', self::SPIRITUEUX, 'pce', 1, 3760],
        120 => ['Whisky', 'Whisky', self::SPIRITUEUX, 'pce', 1, 2400],
        121 => ['Vodka', 'Vodka', self::SPIRITUEUX, 'pce', 1, 3880],
        122 => ['Vodka Grey Goose', 'Vodka Grey Goose', self::SPIRITUEUX, 'pce', 1, 42178],
        123 => ['Vodka Absolut', 'Vodka Absolut', self::SPIRITUEUX, 'pce', 1, 12700],
        124 => ['Whisky Jack Daniel\'s', 'Whisky Jack Daniel\'s', self::SPIRITUEUX, 'pce', 1, 21800],
        125 => ['Whisky Chivas', 'Whisky Chivas', self::SPIRITUEUX, 'pce', 1, 12920],
        126 => ['Rhum Diplomatico', 'Rhum Diplomatico', self::SPIRITUEUX, 'pce', 1, 42178],
        127 => ['Rhum Havana Club', 'Rhum Havana Club', self::SPIRITUEUX, 'pce', 1, 14250],
        128 => ['Vermouth', 'Vermouth', self::SPIRITUEUX, 'pce', 1, 11929],
        129 => ['Martini Rosso', 'Martini Rosso', self::SPIRITUEUX, 'pce', 1, 11929],
        130 => ['Martini Bianco', 'Martini Bianco', self::SPIRITUEUX, 'pce', 1, 12150],

        131 => ['Sacs poubelle', 'Sacs poubelle (paquet)', self::HYGIENE, 'pce', 6, 9000],
        132 => ['Essuie-tout (Sopalin)', 'Essuie-tout (rouleau)', self::HYGIENE, 'pce', 3, 4695],
        133 => ['Papier aluminium', 'Papier aluminium', self::HYGIENE, 'pce', 1, 2595],
        134 => ['Poches à douille', 'Poches à douille (paquet)', self::HYGIENE, 'pce', 0.5, 11500],
    ];

    public function handle(StockService $stock): int
    {
        $site = $this->site();

        if ($site === null) {
            return $this->option('site') ? self::FAILURE : self::SUCCESS;
        }

        if (MouvementStock::query()->where('site_id', $site->id)->where('note', self::NOTE)->exists()) {
            $this->info("Stock d'ouverture déjà enregistré pour « {$site->nom} » : rien à faire.");

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        DB::beginTransaction();

        try {
            $rapport = $this->enregistrer($stock, $site);
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        $this->table(['N°', 'Désignation', 'Matière', 'Qté', 'Unité', 'Prix unitaire', 'Valeur', ''], $rapport['lignes']);

        $total = number_format($rapport['total'], 2, ',', ' ');
        $creees = $rapport['creees'];

        if ($dryRun) {
            $this->warn("Simulation, rien n'a été enregistré. Site « {$site->nom} » : ".count(self::LIGNES)." lignes, {$creees} matière(s) à créer, valeur {$total} FCFA.");
        } else {
            $this->info("Stock d'ouverture enregistré pour « {$site->nom} » : ".count(self::LIGNES)." lignes, {$creees} matière(s) créée(s), valeur {$total} FCFA.");
        }

        return self::SUCCESS;
    }

    /**
     * @return array{lignes: list<list<string>>, total: float, creees: int}
     *
     * @throws RuntimeException
     */
    private function enregistrer(StockService $stock, Site $site): array
    {
        $unites = [];
        $matieres = [];
        $lignes = [];
        $total = 0.0;
        $creees = 0;

        foreach (self::LIGNES as $numero => [$designation, $libelle, $categorie, $symbole, $quantite, $valeur]) {
            $unites[$symbole] ??= UniteDeMesure::query()->firstOrCreate(
                ['symbole' => $symbole],
                ['libelle' => self::LIBELLES_UNITES[$symbole]],
            );

            $etat = 'existante';

            if (! isset($matieres[$libelle])) {
                $matiere = MatierePremiere::query()->with('unite')->where('libelle', $libelle)->first();

                if ($matiere === null) {
                    $matiere = MatierePremiere::query()->create([
                        'libelle' => $libelle,
                        'categorie_id' => CategorieMatierePremiere::query()->firstOrCreate(['libelle' => $categorie])->id,
                        'unite_de_mesure_id' => $unites[$symbole]->id,
                    ]);
                    $creees++;
                    $etat = 'créée';
                } elseif ($matiere->unite_de_mesure_id !== $unites[$symbole]->id) {
                    throw new RuntimeException("La matière « {$libelle} » est suivie en « {$matiere->unite?->symbole} », pas en « {$symbole} » : rien n'a été enregistré.");
                } elseif (! $matiere->isActif()) {
                    throw new RuntimeException("La matière « {$libelle} » est inactive : rien n'a été enregistré.");
                }

                $matieres[$libelle] = $matiere;
            }

            $prixUnitaire = $valeur / $quantite;

            $stock->entree(
                matierePremiereId: $matieres[$libelle]->id,
                siteId: $site->id,
                quantite: (float) $quantite,
                prixUnitaireReel: $prixUnitaire,
                type: MouvementType::EntreeReception,
                userId: null,
                note: self::NOTE,
            );

            $total += $valeur;
            $lignes[] = [
                (string) $numero,
                $designation,
                $libelle,
                $this->nombre($quantite, 3),
                $symbole,
                $this->nombre($prixUnitaire, 2),
                $this->nombre($valeur, 2),
                $etat,
            ];
        }

        return ['lignes' => $lignes, 'total' => $total, 'creees' => $creees];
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
            ? 'Aucun site « Marcory » sur cette instance : stock d\'ouverture non enregistré. Préciser --site=CODE pour le viser.'
            : 'Plusieurs sites « Marcory » ('.$sites->pluck('code')->join(', ').') : préciser --site=CODE.');

        return null;
    }

    private function nombre(float|int $valeur, int $decimales): string
    {
        return number_format((float) $valeur, $decimales, ',', ' ');
    }
}
