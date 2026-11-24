<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatutFicheTechnique;
use App\Exceptions\ProduitException;
use App\Models\MenuSection;
use App\Models\Produit;
use Illuminate\Support\Facades\DB;

/**
 * Composition des menus : un menu est un produit `est_menu` découpé en
 * sections, chacune proposant des produits du catalogue.
 *
 * Les sections sont reprises par leur id : une ligne de commande vendue garde
 * le lien vers sa section tant que celle-ci existe.
 */
class MenuService
{
    /**
     * Remplace la composition du menu par celle fournie : les sections
     * transmises avec un id sont modifiées, les nouvelles créées, les absentes
     * supprimées. L'ordre vient de la position dans le tableau.
     *
     * @param  array<int, array{id?: int|null, libelle: string, nombre_choix: int, produits: array<int, array{produit_id: int, supplement?: float|int|string|null}>}>  $sections
     *
     * @throws ProduitException
     */
    public function composer(Produit $menu, array $sections): Produit
    {
        if (! $menu->est_menu) {
            throw ProduitException::pasUnMenu($menu->id);
        }

        // L'ordre est la position dans le tableau : on la rétablit par l'index,
        // que la validation de Laravel ne conserve pas quand un champ optionnel
        // (l'id) n'est présent que sur certaines sections.
        ksort($sections);
        foreach ($sections as &$section) {
            ksort($section['produits']);
        }
        unset($section);

        $this->assertComposantsValides($menu, $sections);

        DB::transaction(function () use ($menu, $sections): void {
            $existantes = $menu->sectionsMenu()->get()->keyBy('id');

            foreach ($sections as $data) {
                if (isset($data['id']) && ! $existantes->has($data['id'])) {
                    throw ProduitException::sectionEtrangere((int) $data['id']);
                }
            }

            $conservees = collect($sections)->pluck('id')->filter()->map(fn ($id): int => (int) $id)->all();
            $menu->sectionsMenu()->whereNotIn('id', $conservees)->delete();

            foreach (array_values($sections) as $rang => $data) {
                /** @var MenuSection $section */
                $section = isset($data['id']) ? $existantes->get($data['id']) : new MenuSection(['produit_id' => $menu->id]);
                $section->fill([
                    'libelle' => $data['libelle'],
                    'nombre_choix' => (int) $data['nombre_choix'],
                    'ordre' => $rang + 1,
                ]);
                $section->save();

                $section->propositions()->delete();
                foreach (array_values($data['produits']) as $position => $proposition) {
                    $section->propositions()->create([
                        'produit_id' => (int) $proposition['produit_id'],
                        'supplement' => $proposition['supplement'] ?? 0,
                        'ordre' => $position + 1,
                    ]);
                }
            }
        });

        return $this->chargerComposition($menu);
    }

    /**
     * Charge la composition avec ce qu'il faut pour l'afficher et l'estimer :
     * catégorie et fiche active de chaque produit proposé.
     */
    public function chargerComposition(Produit $menu): Produit
    {
        return $menu->load([
            'sectionsMenu.propositions.produit.categorie',
            'sectionsMenu.propositions.produit.fichesTechniques' => fn ($query) => $query
                ->where('statut', StatutFicheTechnique::Active->value),
        ]);
    }

    /**
     * Coût matière du menu selon les choix du client : le moins cher et le plus
     * cher possibles. `complet` est faux si un produit proposé n'a pas de fiche
     * active — son coût est alors inconnu et compté pour 0.
     *
     * Suppose la composition chargée ({@see chargerComposition()}).
     *
     * @return array{min: float, max: float, complet: bool}
     */
    public function coutEstime(Produit $menu): array
    {
        $min = 0.0;
        $max = 0.0;
        $complet = true;

        foreach ($menu->sectionsMenu as $section) {
            $couts = $section->propositions->map(function ($proposition) use (&$complet): float {
                $fiche = $proposition->produit?->fichesTechniques->first();
                if ($fiche === null) {
                    $complet = false;

                    return 0.0;
                }

                return (float) $fiche->cout_matiere;
            });

            if ($couts->isEmpty()) {
                continue;
            }

            $min += $section->nombre_choix * $couts->min();
            $max += $section->nombre_choix * $couts->max();
        }

        return ['min' => round($min, 2), 'max' => round($max, 2), 'complet' => $complet];
    }

    /**
     * Un menu ne contient ni lui-même ni un autre menu.
     *
     * @param  array<int, array{produits: array<int, array{produit_id: int}>}>  $sections
     *
     * @throws ProduitException
     */
    private function assertComposantsValides(Produit $menu, array $sections): void
    {
        $ids = collect($sections)->flatMap(fn (array $s): array => array_column($s['produits'], 'produit_id'))->unique();

        $menus = Produit::query()->whereIn('id', $ids)->where('est_menu', true)->first();

        if ($menus !== null) {
            throw ProduitException::menuDansUnMenu($menus->libelle);
        }

        if ($ids->contains($menu->id)) {
            throw ProduitException::menuDansUnMenu($menu->libelle);
        }
    }
}
