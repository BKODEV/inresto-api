<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\LecteurXlsx;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Convertit un « point financier » tenu à la main sous Excel (feuille COMPLET :
 * Date | Service | Logement | Détail | Quantité | Montant | Total | Facture
 * client | Statut) en un CSV normalisé, une ligne par article vendu, que
 * {@see ImporterVentesDifferees} enregistre ensuite.
 *
 * Le CSV est l'étape de relecture : il se versionne, se corrige à la main et
 * reste fidèle aux libellés du fichier (la correspondance avec le catalogue se
 * fait à l'import).
 *
 * Lecture du fichier :
 * - la date et le service ne sont écrits qu'en tête de bloc : ils valent pour
 *   les lignes suivantes ;
 * - une cellule « Logement » renseignée ouvre une nouvelle note ; les lignes
 *   suivantes sans logement complètent cette note. Un article sans logement
 *   en tête de service ouvre une note « Client non précisé » ;
 * - les lignes de total sont ignorées : les montants se recalculent
 *   (quantité × prix) ;
 * - une quantité absente se déduit du total de la ligne (total ÷ prix), et
 *   inversement ; sinon la ligne est rejetée et signalée ;
 * - « compris » dans le statut = petit-déjeuner inclus dans l'hébergement ;
 *   tout autre statut (Payé, Réglé, vide) = réglé. Une ligne sans statut prend
 *   celui de la note.
 *
 *   php artisan inresto:ventes-differees:convertir "POINT FINANCIER.xlsx"
 */
#[Signature('inresto:ventes-differees:convertir
    {fichier : Classeur .xlsx du point financier}
    {--feuille=COMPLET : Feuille à lire}
    {--sortie= : Fichier CSV à écrire (par défaut : database/data/ventes-differees/<début>_<fin>.csv)}
    {--force : Écrase le CSV s\'il existe déjà}')]
#[Description('Convertit un point financier Excel en CSV de ventes à importer.')]
class ConvertirVentesDifferees extends Command
{
    public const ENTETES = ['date', 'service', 'note', 'client', 'libelle', 'quantite', 'prix_unitaire', 'reglement', 'ligne_source'];

    public const REGLEMENT_PAYE = 'paye';

    public const REGLEMENT_COMPRIS = 'compris';

    /** Consommé, pas encore réglé : la note reste due, à son jour. */
    public const REGLEMENT_IMPAYE = 'impaye';

    public const REGLEMENT_VIREMENT = 'virement';

    public const REGLEMENT_CARTE = 'carte';

    /** Suivi d'une date : réglé en espèces un autre jour, ex. « paye_le:2026-12-26 ». */
    public const REGLEMENT_PAYE_LE = 'paye_le:';

    public const SERVICES = ['pdj', 'midi', 'soir'];

    public const CLIENT_NON_PRECISE = 'Client non précisé';

    public function handle(LecteurXlsx $lecteur): int
    {
        $fichier = (string) $this->argument('fichier');

        try {
            $lignes = $lecteur->lignes($fichier, (string) $this->option('feuille'));
            ['ventes' => $ventes, 'rejets' => $rejets] = $this->analyser($lignes);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($ventes === []) {
            $this->error('Aucune vente lue dans le fichier.');

            return self::FAILURE;
        }

        $dates = array_column($ventes, 'date');
        $sortie = $this->option('sortie')
            ?: database_path('data/ventes-differees/'.min($dates).'_'.max($dates).'.csv');

        if (File::exists($sortie) && ! $this->option('force')) {
            $this->error("« {$sortie} » existe déjà : --force pour l'écraser.");

            return self::FAILURE;
        }

        File::ensureDirectoryExists(dirname($sortie));
        File::put($sortie, $this->csv($ventes));

        $this->recapituler($ventes, $rejets);
        $this->info(count($ventes)." ligne(s) écrite(s) dans {$sortie}.");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<string, string|float>>  $lignes
     * @return array{ventes: list<array<string, string|int|float>>, rejets: list<array{ligne: int, libelle: string, raison: string}>}
     *
     * @throws RuntimeException
     */
    public function analyser(array $lignes): array
    {
        $entete = $this->ligneEntete($lignes);
        $ventes = [];
        $rejets = [];
        $date = null;
        $service = null;
        $note = null;
        $numeros = [];

        foreach ($lignes as $numero => $cellules) {
            if ($numero <= $entete) {
                continue;
            }

            $cellules = array_map(fn ($v) => is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v)) : $v, $cellules);

            if ($this->estUnTotal($cellules)) {
                continue;
            }

            if (isset($cellules['A']) && is_float($cellules['A'])) {
                $date = $this->dateExcel($cellules['A']);
            }

            if (isset($cellules['B']) && is_string($cellules['B'])) {
                $service = $this->service($cellules['B'], $numero);
            }

            $libelle = isset($cellules['D']) ? (string) $cellules['D'] : '';

            $client = isset($cellules['C']) ? (string) $cellules['C'] : '';
            $sansNote = $note === null || $note['date'] !== $date || $note['service'] !== $service;

            // Un article sans logement en tête de service ouvre une note anonyme :
            // la vente a eu lieu, seul le client manque.
            if ($client !== '' || ($libelle !== '' && $sansNote)) {
                if ($date === null || $service === null) {
                    throw new RuntimeException("Ligne {$numero} : note sans date ni service au-dessus.");
                }

                $cle = $date.'|'.$service;
                $numeros[$cle] = ($numeros[$cle] ?? 0) + 1;
                $note = [
                    'date' => $date,
                    'service' => $service,
                    'numero' => $numeros[$cle],
                    'client' => $client !== '' ? $client : self::CLIENT_NON_PRECISE,
                    'statut' => $this->reglement($cellules['I'] ?? null),
                ];
            }

            if ($libelle === '') {
                continue;
            }

            [$quantite, $prix] = $this->quantiteEtPrix($cellules);

            if ($quantite === null || $prix === null) {
                $rejets[] = ['ligne' => $numero, 'libelle' => $libelle, 'raison' => 'quantité ou prix manquant'];

                continue;
            }

            $ventes[] = [
                'date' => $note['date'],
                'service' => $note['service'],
                'note' => $note['numero'],
                'client' => $note['client'],
                'libelle' => $libelle,
                'quantite' => $quantite,
                'prix_unitaire' => $prix,
                'reglement' => isset($cellules['I']) ? $this->reglement($cellules['I']) : $note['statut'],
                'ligne_source' => $numero,
            ];
        }

        return ['ventes' => $ventes, 'rejets' => $rejets];
    }

    /**
     * @param  array<int, array<string, string|float>>  $lignes
     *
     * @throws RuntimeException
     */
    private function ligneEntete(array $lignes): int
    {
        foreach ($lignes as $numero => $cellules) {
            if (mb_strtolower(trim((string) ($cellules['A'] ?? ''))) === 'date'
                && str_starts_with(mb_strtolower(trim((string) ($cellules['D'] ?? ''))), 'détail')) {
                return $numero;
            }
        }

        throw new RuntimeException('En-tête « Date | Service | Logement | Détail… » introuvable.');
    }

    /**
     * @param  array<string, string|float>  $cellules
     */
    private function estUnTotal(array $cellules): bool
    {
        foreach (['A', 'B', 'C', 'D'] as $colonne) {
            $texte = mb_strtoupper((string) ($cellules[$colonne] ?? ''));

            if (str_starts_with($texte, 'TOTAL') || str_starts_with($texte, 'SERVICE DU') || str_starts_with($texte, 'SERVICE ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws RuntimeException
     */
    private function service(string $libelle, int $numero): string
    {
        $cle = mb_strtoupper(trim($libelle));

        return match (true) {
            in_array($cle, ['PDJ', 'PETIT DEJEUNER', 'PETIT DÉJEUNER', 'PETIT-DÉJEUNER', 'PETIT-DEJEUNER'], true) => 'pdj',
            in_array($cle, ['MIDI', 'DEJEUNER', 'DÉJEUNER'], true) => 'midi',
            in_array($cle, ['SOIR', 'DINER', 'DÎNER'], true) => 'soir',
            default => throw new RuntimeException("Ligne {$numero} : service « {$libelle} » inconnu (PDJ, MIDI, SOIR…)."),
        };
    }

    private function reglement(string|float|null $statut): string
    {
        return str_contains(mb_strtolower((string) $statut), 'compris')
            ? self::REGLEMENT_COMPRIS
            : self::REGLEMENT_PAYE;
    }

    /**
     * @param  array<string, string|float>  $cellules
     * @return array{0: float|null, 1: float|null}
     */
    private function quantiteEtPrix(array $cellules): array
    {
        $nombre = fn (string $colonne): ?float => isset($cellules[$colonne]) && is_float($cellules[$colonne]) && $cellules[$colonne] > 0
            ? $cellules[$colonne]
            : null;

        $quantite = $nombre('E');
        $prix = $nombre('F');
        $total = $nombre('G');

        if ($quantite === null && $prix !== null && $total !== null) {
            $quantite = $total / $prix;
        }

        if ($prix === null && $quantite !== null && $total !== null) {
            $prix = $total / $quantite;
        }

        return [$quantite, $prix];
    }

    private function dateExcel(float $serie): string
    {
        return Carbon::create(1899, 12, 30)->addDays((int) $serie)->toDateString();
    }

    /**
     * @param  list<array<string, string|int|float>>  $ventes
     */
    private function csv(array $ventes): string
    {
        $flux = fopen('php://temp', 'r+');
        fputcsv($flux, self::ENTETES, ';', '"', '');

        foreach ($ventes as $vente) {
            fputcsv($flux, array_map(fn ($v) => is_float($v) ? $this->nombre($v) : $v, $vente), ';', '"', '');
        }

        rewind($flux);
        $contenu = stream_get_contents($flux);
        fclose($flux);

        return $contenu;
    }

    private function nombre(float $valeur): string
    {
        return rtrim(rtrim(number_format($valeur, 3, '.', ''), '0'), '.');
    }

    /**
     * @param  list<array<string, string|int|float>>  $ventes
     * @param  list<array{ligne: int, libelle: string, raison: string}>  $rejets
     */
    private function recapituler(array $ventes, array $rejets): void
    {
        $parJour = [];

        foreach ($ventes as $vente) {
            $montant = (float) $vente['quantite'] * (float) $vente['prix_unitaire'];
            $parJour[$vente['date']][$vente['service']] = ($parJour[$vente['date']][$vente['service']] ?? 0) + $montant;
            $parJour[$vente['date']][$vente['reglement']] = ($parJour[$vente['date']][$vente['reglement']] ?? 0) + $montant;
        }

        ksort($parJour);
        $format = fn (float $v): string => number_format($v, 0, ',', ' ');
        $total = 0.0;

        $this->table(
            ['Date', 'PDJ', 'Midi', 'Soir', 'Total', 'dont réglé', 'dont compris'],
            collect($parJour)->map(function (array $jour, string $date) use ($format, &$total): array {
                $totalJour = ($jour['pdj'] ?? 0) + ($jour['midi'] ?? 0) + ($jour['soir'] ?? 0);
                $total += $totalJour;

                return [
                    $date,
                    $format($jour['pdj'] ?? 0),
                    $format($jour['midi'] ?? 0),
                    $format($jour['soir'] ?? 0),
                    $format($totalJour),
                    $format($jour[self::REGLEMENT_PAYE] ?? 0),
                    $format($jour[self::REGLEMENT_COMPRIS] ?? 0),
                ];
            })->values()->all(),
        );

        $this->line('Total : '.$format($total).' FCFA');

        if ($rejets !== []) {
            $this->warn(count($rejets).' ligne(s) rejetée(s), à compléter dans le fichier :');
            $this->table(['Ligne', 'Libellé', 'Raison'], $rejets);
        }
    }
}
