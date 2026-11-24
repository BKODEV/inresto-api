<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Menu\ComposerMenuRequest;
use App\Http\Resources\ProduitResource;
use App\Models\Produit;
use App\Services\MenuService;
use Illuminate\Http\JsonResponse;

/**
 * Composition d'un menu : ses sections et les produits proposés. Lue avec le
 * détail du produit (GET /produits/{produit}).
 */
class MenuCompositionController extends Controller
{
    public function __construct(private readonly MenuService $service) {}

    public function update(ComposerMenuRequest $request, Produit $produit): JsonResponse
    {
        $menu = $this->service->composer($produit, $request->validated('sections'));

        return ApiResponse::updated(
            new ProduitResource($menu->load('categorie')),
            'Composition du menu enregistrée.'
        );
    }
}
