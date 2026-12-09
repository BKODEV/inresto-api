<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\MatierePremiere\ChangerUniteMatiereRequest;
use App\Http\Requests\MatierePremiere\StoreMatierePremiereRequest;
use App\Http\Requests\MatierePremiere\UpdateMatierePremiereRequest;
use App\Http\Resources\MatierePremiereResource;
use App\Models\MatierePremiere;
use App\Models\UniteDeMesure;
use App\Services\ChangementUniteMatiereService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MatierePremiereController extends Controller
{
    /**
     * Liste les matières premières (recherche par libellé, filtres catégorie et statut, pagination).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', MatierePremiere::class);

        $matieresPremieres = MatierePremiere::query()
            ->select('matieres_premieres.*')
            ->addSelect(ChangementUniteMatiereService::expressionUniteVerrouillee())
            ->with(['categorie', 'unite'])
            ->when(
                $request->filled('libelle'),
                fn (Builder $query) => $query->where('libelle', 'like', '%'.$request->string('libelle').'%')
            )
            ->when(
                $request->filled('categorie_id'),
                fn (Builder $query) => $query->where('categorie_id', $request->integer('categorie_id'))
            )
            ->when(
                $request->filled('statut'),
                fn (Builder $query) => $query->where('statut', $request->string('statut'))
            )
            ->orderBy('libelle')
            ->paginate($request->integer('per_page', 15));

        return ApiResponse::success([
            'matieres_premieres' => MatierePremiereResource::collection($matieresPremieres->items()),
            'pagination' => [
                'total' => $matieresPremieres->total(),
                'par_page' => $matieresPremieres->perPage(),
                'page_courante' => $matieresPremieres->currentPage(),
                'derniere_page' => $matieresPremieres->lastPage(),
            ],
        ], 'Matières premières récupérées.');
    }

    /**
     * Crée une nouvelle matière première.
     */
    public function store(StoreMatierePremiereRequest $request): JsonResponse
    {
        $matierePremiere = MatierePremiere::create($request->validated());
        $matierePremiere->load(['categorie', 'unite']);

        return ApiResponse::created(
            new MatierePremiereResource($matierePremiere),
            'Matière première créée avec succès.'
        );
    }

    /**
     * Affiche une matière première.
     */
    public function show(MatierePremiere $matiere_premiere): JsonResponse
    {
        $this->authorize('view', $matiere_premiere);

        $matiere_premiere->load(['categorie', 'unite']);
        $matiere_premiere->unite_verrouillee = app(ChangementUniteMatiereService::class)->usages($matiere_premiere) !== [];

        return ApiResponse::success(
            new MatierePremiereResource($matiere_premiere),
            'Matière première récupérée.'
        );
    }

    /**
     * Met à jour une matière première (stock_courant et pmp ne sont jamais modifiables ici).
     */
    public function update(UpdateMatierePremiereRequest $request, MatierePremiere $matiere_premiere): JsonResponse
    {
        $matiere_premiere->update($request->validated());
        $matiere_premiere->load(['categorie', 'unite']);
        $matiere_premiere->unite_verrouillee = app(ChangementUniteMatiereService::class)->usages($matiere_premiere) !== [];

        return ApiResponse::updated(
            new MatierePremiereResource($matiere_premiere),
            'Matière première mise à jour avec succès.'
        );
    }

    /**
     * Ce que donnerait le changement d'unité (stock, PMP, fiches…), sans rien écrire.
     */
    public function apercuChangementUnite(ChangerUniteMatiereRequest $request, MatierePremiere $matiere_premiere, ChangementUniteMatiereService $service): JsonResponse
    {
        $apercu = $service->apercu(
            $matiere_premiere,
            UniteDeMesure::query()->findOrFail($request->integer('unite_de_mesure_id')),
            (float) $request->input('facteur'),
        );

        return ApiResponse::success($apercu, 'Aperçu du changement d\'unité.');
    }

    /**
     * Change l'unité de stockage en convertissant stock, PMP, fiches, sous-recettes,
     * catalogue et inventaires en cours.
     */
    public function changerUnite(ChangerUniteMatiereRequest $request, MatierePremiere $matiere_premiere, ChangementUniteMatiereService $service): JsonResponse
    {
        $matiere = $service->changer(
            $matiere_premiere,
            UniteDeMesure::query()->findOrFail($request->integer('unite_de_mesure_id')),
            (float) $request->input('facteur'),
            $request->user()->id,
        );
        $matiere->unite_verrouillee = true;

        return ApiResponse::updated(new MatierePremiereResource($matiere), 'Unité de la matière changée.');
    }

    /**
     * Supprime une matière première (soft delete).
     */
    public function destroy(MatierePremiere $matiere_premiere): JsonResponse
    {
        $this->authorize('delete', $matiere_premiere);

        $matiere_premiere->delete();

        return ApiResponse::deleted('Matière première supprimée avec succès.');
    }
}
