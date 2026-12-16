<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\PointDeVente\StorePointDeVenteRequest;
use App\Http\Requests\PointDeVente\UpdatePointDeVenteRequest;
use App\Http\Resources\PointDeVenteResource;
use App\Models\PointDeVente;
use App\Support\SitePerimetre;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PointDeVenteController extends Controller
{
    /**
     * Liste les points de vente du périmètre de l'utilisateur.
     *
     * Ouverte à tout utilisateur connecté : plan de tables, commandes,
     * encaissement, KDS et pass ne fonctionnent qu'une fois un point de vente
     * choisi. La réserver à `point-de-vente.view` (une permission de
     * paramétrage) laissait serveurs, caissiers et cuisiniers devant
     * « aucun point de vente dans ce site ». Bornée au périmètre en contrepartie.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PointDeVente::class);

        $sites = SitePerimetre::autorises($request->user());

        return ApiResponse::success(
            PointDeVenteResource::collection(
                PointDeVente::query()
                    ->when($sites !== null, fn ($query) => $query->whereIn('site_id', $sites))
                    ->get()
            ),
            'Points de vente récupérés.'
        );
    }

    /**
     * Crée un nouveau point de vente, doté d'une caisse principale par défaut.
     * Le couple (PDV + caisse) est créé de façon atomique : un PDV ne naît jamais
     * sans caisse. L'utilisateur reste libre ensuite d'en ajouter, modifier ou
     * supprimer (voir CaisseController). Auto-création réservée à cette voie HTTP
     * pour ne pas polluer les factories/seeders.
     */
    public function store(StorePointDeVenteRequest $request): JsonResponse
    {
        $pointDeVente = DB::transaction(function () use ($request) {
            $pointDeVente = PointDeVente::create($request->validated());
            $pointDeVente->caisses()->create(['libelle' => 'Caisse principale']);

            return $pointDeVente;
        });

        $pointDeVente->loadCount('caisses');

        return ApiResponse::created(
            new PointDeVenteResource($pointDeVente),
            'Point de vente créé avec succès.'
        );
    }

    /**
     * Affiche un point de vente.
     */
    public function show(PointDeVente $pointDeVente): JsonResponse
    {
        $this->authorize('view', $pointDeVente);

        // Détail du PDV : on embarque ses caisses (avec leur nombre de sessions,
        // qui détermine si une caisse est supprimable) + le site parent.
        $pointDeVente->load([
            'site',
            'caisses' => fn ($query) => $query->withCount('sessions')->orderBy('libelle'),
        ]);
        $pointDeVente->loadCount('caisses');

        return ApiResponse::success(
            new PointDeVenteResource($pointDeVente),
            'Point de vente récupéré.'
        );
    }

    /**
     * Met à jour un point de vente.
     */
    public function update(UpdatePointDeVenteRequest $request, PointDeVente $pointDeVente): JsonResponse
    {
        $pointDeVente->update($request->validated());

        return ApiResponse::updated(
            new PointDeVenteResource($pointDeVente),
            'Point de vente mis à jour avec succès.'
        );
    }

    /**
     * Supprime un point de vente.
     */
    public function destroy(PointDeVente $pointDeVente): JsonResponse
    {
        $this->authorize('delete', $pointDeVente);

        $pointDeVente->delete();

        return ApiResponse::deleted('Point de vente supprimé avec succès.');
    }
}
