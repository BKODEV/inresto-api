<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Caisse;
use App\Models\User;

class CaissePolicy
{
    public function before(User $user, string $_ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    /**
     * Donnée de référence des écrans de service (ouverture de session, ventes, pourboires — le caissier n'a pas `caisse.view`, permission de paramétrage ; la liste est bornée au périmètre par le contrôleur) : tout
     * utilisateur connecté la lit. Les écritures gardent leurs permissions.
     */
    public function viewAny(User $_user): bool
    {
        return true;
    }

    public function view(User $user, Caisse $_caisse): bool
    {
        return $user->can('caisse.view');
    }

    public function create(User $user): bool
    {
        return $user->can('caisse.create');
    }

    public function update(User $user, Caisse $_caisse): bool
    {
        return $user->can('caisse.update');
    }

    public function delete(User $user, Caisse $_caisse): bool
    {
        return $user->can('caisse.delete');
    }
}
