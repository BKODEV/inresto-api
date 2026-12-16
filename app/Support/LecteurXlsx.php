<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Lecture minimale d'un classeur .xlsx (valeurs seulement, formules déjà
 * calculées par le tableur), sans dépendance : un .xlsx est une archive zip de
 * XML. Suffit pour reprendre les fichiers de suivi tenus à la main.
 */
class LecteurXlsx
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * Lignes non vides d'une feuille, indexées par leur numéro dans le tableur ;
     * chaque ligne associe la lettre de colonne à la valeur (texte ou nombre).
     *
     * @return array<int, array<string, string|float>>
     *
     * @throws RuntimeException
     */
    public function lignes(string $chemin, string $feuille): array
    {
        $zip = new ZipArchive;

        if ($zip->open($chemin) !== true) {
            throw new RuntimeException("Impossible d'ouvrir le classeur « {$chemin} ».");
        }

        try {
            $textes = $this->textesPartages($zip);
            $xml = $this->xml($zip, $this->cheminFeuille($zip, $feuille));
        } finally {
            $zip->close();
        }

        $lignes = [];

        foreach ($xml->children(self::NS_MAIN)->sheetData->row as $row) {
            $cellules = [];

            foreach ($row->c as $c) {
                $attributs = $c->attributes();

                $valeur = $this->valeur($c, $textes);

                if ($valeur === null || $valeur === '') {
                    continue;
                }

                $cellules[preg_replace('/\d+/', '', (string) $attributs['r'])] = $valeur;
            }

            if ($cellules !== []) {
                $lignes[(int) $row->attributes()['r']] = $cellules;
            }
        }

        return $lignes;
    }

    /**
     * @param  list<string>  $textes
     */
    private function valeur(SimpleXMLElement $c, array $textes): string|float|null
    {
        $type = (string) $c->attributes()['t'];

        if ($type === 'inlineStr') {
            return $this->texte($c->is);
        }

        if (! isset($c->v)) {
            return null;
        }

        $brut = (string) $c->v;

        return match ($type) {
            's' => $textes[(int) $brut] ?? '',
            'str', 'e' => $brut,
            'b' => (float) $brut,
            default => is_numeric($brut) ? (float) $brut : $brut,
        };
    }

    /**
     * @return list<string>
     */
    private function textesPartages(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $textes = [];

        foreach ($this->xml($zip, 'xl/sharedStrings.xml')->children(self::NS_MAIN)->si as $si) {
            $textes[] = $this->texte($si);
        }

        return $textes;
    }

    /**
     * Texte d'un nœud, y compris les fragments mis en forme (`r/t`).
     */
    private function texte(SimpleXMLElement $noeud): string
    {
        $noeud->registerXPathNamespace('m', self::NS_MAIN);

        return implode('', array_map('strval', $noeud->xpath('.//m:t') ?: []));
    }

    /**
     * @throws RuntimeException
     */
    private function cheminFeuille(ZipArchive $zip, string $feuille): string
    {
        $classeur = $this->xml($zip, 'xl/workbook.xml');
        $relationId = null;
        $disponibles = [];

        foreach ($classeur->children(self::NS_MAIN)->sheets->sheet as $sheet) {
            $nom = trim((string) $sheet->attributes()['name']);
            $disponibles[] = $nom;

            if (mb_strtolower($nom) === mb_strtolower(trim($feuille))) {
                $relationId = (string) $sheet->attributes(self::NS_REL)['id'];
            }
        }

        if ($relationId === null) {
            throw new RuntimeException("Feuille « {$feuille} » introuvable (feuilles : ".implode(', ', $disponibles).').');
        }

        foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->Relationship as $relation) {
            if ((string) $relation['Id'] === $relationId) {
                $cible = ltrim((string) $relation['Target'], '/');

                return str_starts_with($cible, 'xl/') ? $cible : 'xl/'.$cible;
            }
        }

        throw new RuntimeException("Feuille « {$feuille} » : fichier introuvable dans le classeur.");
    }

    /**
     * @throws RuntimeException
     */
    private function xml(ZipArchive $zip, string $chemin): SimpleXMLElement
    {
        $contenu = $zip->getFromName($chemin);

        if ($contenu === false) {
            throw new RuntimeException("Entrée « {$chemin} » absente du classeur.");
        }

        return new SimpleXMLElement($contenu, LIBXML_NONET);
    }
}
