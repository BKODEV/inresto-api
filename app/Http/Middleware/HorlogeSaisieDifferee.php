<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CommandeClient;
use App\Models\SessionCaisse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remonte l'horloge pour une note en saisie différée.
 *
 * Tout ce qui se fait sur une note d'une session de rattrapage — création,
 * envoi, service, paiement, encaissement, annulation, déstockage — est daté à
 * l'ouverture de cette session : la vente compte au jour où elle a eu lieu,
 * dans le reporting comme dans le stock. Plutôt que de passer une date à
 * chaque service, l'horloge de la requête est fixée, puis rendue.
 *
 * Seul le porteur de `session_caisse.saisie_differee` modifie ces notes.
 */
class HorlogeSaisieDifferee
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $this->sessionVisee($request);

        // Lire une note différée (détail, addition) reste ouvert : seule
        // l'écriture est réservée et datée.
        if ($session === null || ! $session->estSaisieDifferee() || $request->isMethodSafe()) {
            return $next($request);
        }

        $session->loadMissing('caisse.pointDeVente');

        if ($request->user()?->cannot('saisieDifferee', [SessionCaisse::class, $session->caisse]) ?? true) {
            abort(403, 'Cette note appartient à une saisie différée : elle est réservée aux personnes habilitées au rattrapage.');
        }

        if (! $session->estOuverte()) {
            return $next($request);
        }

        // L'horloge d'avant est rendue telle quelle : normalement aucune, une
        // horloge figée dans un test ou une commande d'import sinon.
        $avant = Carbon::getTestNow();
        Carbon::setTestNow($session->ouvert_le);

        try {
            return $next($request);
        } finally {
            Carbon::setTestNow($avant);
        }
    }

    private function sessionVisee(Request $request): ?SessionCaisse
    {
        $commande = $request->route('commande');

        if ($commande instanceof CommandeClient) {
            return $commande->sessionCaisse;
        }

        $session = $request->route('session');

        if ($session instanceof SessionCaisse) {
            return $session;
        }

        $sessionId = $request->input('session_caisse_id');

        if ($request->isMethod('post') && is_numeric($sessionId)) {
            return SessionCaisse::query()->find((int) $sessionId);
        }

        return null;
    }
}
