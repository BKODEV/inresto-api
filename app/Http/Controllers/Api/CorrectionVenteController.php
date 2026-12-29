<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\CorrectionVente\AnnulerVenteRequest;
use App\Http\Requests\CorrectionVente\CorrigerVenteRequest;
use App\Http\Requests\CorrectionVente\ReglerImpayeRequest;
use App\Http\Resources\CommandeClientResource;
use App\Http\Resources\CorrectionVenteResource;
use App\Models\CommandeClient;
use App\Models\CorrectionVente;
use App\Services\CorrectionVenteService;
use Illuminate\Http\JsonResponse;

/**
 * Corrections après coup : réécrire ou annuler une vente passée, encaisser un
 * impayé resté dans une session fermée, relire l'historique d'une note.
 */
class CorrectionVenteController extends Controller
{
    private const RELATIONS = ['table', 'sessionCaisse', 'lignes.produit', 'paiements.modePaiement', 'user', 'encaissePar'];

    public function __construct(private readonly CorrectionVenteService $service) {}

    public function index(CommandeClient $commande): JsonResponse
    {
        $this->authorize('corriger', $commande);

        return ApiResponse::success([
            // Avec ses paiements : c'est d'elle que part l'écran de correction.
            'commande' => new CommandeClientResource($commande->load(self::RELATIONS)),
            'corrections' => CorrectionVenteResource::collection(
                $commande->corrections()->with('user')->orderByDesc('id')->get()
            ),
        ], 'Corrections récupérées.');
    }

    public function corriger(CorrigerVenteRequest $request, CommandeClient $commande): JsonResponse
    {
        $correction = $this->service->corriger($commande, $request->validated(), $request->user()->id);

        return $this->reponse($commande, $correction, 'Vente corrigée.');
    }

    public function annuler(AnnulerVenteRequest $request, CommandeClient $commande): JsonResponse
    {
        $correction = $this->service->annuler($commande, $request->validated('motif'), $request->user()->id);

        return $this->reponse($commande, $correction, 'Vente annulée.');
    }

    public function reglerImpaye(ReglerImpayeRequest $request, CommandeClient $commande): JsonResponse
    {
        $this->service->reglerImpaye($commande, $request->validated(), $request->user()->id);

        return ApiResponse::updated(
            new CommandeClientResource($commande->fresh(self::RELATIONS)),
            'Règlement enregistré.'
        );
    }

    private function reponse(CommandeClient $commande, CorrectionVente $correction, string $message): JsonResponse
    {
        return ApiResponse::updated([
            'commande' => new CommandeClientResource($commande->fresh(self::RELATIONS)),
            'avertissements' => $this->service->avertissements($correction),
        ], $message);
    }
}
