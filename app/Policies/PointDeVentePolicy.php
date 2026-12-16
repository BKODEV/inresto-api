<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PointDeVente;
use App\Models\User;

class PointDeVentePolicy
{
    public function before(User $user, string $_ability): ?bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    /**
     * La liste est une donnée de référence dont dépendent tous les écrans de
     * service : tout utilisateur connecté la lit, bornée à son périmètre de
     * sites par le contrôleur. La fiche détaillée (caisses, sessions) reste
     * gardée par `point-de-vente.view`.
     */
    public function viewAny(User $_user): bool
    {
        return true;
    }

    public function view(User $user, PointDeVente $_pointDeVente): bool
    {
        return $user->can('point-de-vente.view');
    }

    public function create(User $user): bool
    {
        return $user->can('point-de-vente.create');
    }

    public function update(User $user, PointDeVente $_pointDeVente): bool
    {
        return $user->can('point-de-vente.update');
    }

    public function delete(User $user, PointDeVente $_pointDeVente): bool
    {
        return $user->can('point-de-vente.delete');
    }
}
