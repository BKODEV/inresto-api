<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CategorieProduit;
use App\Models\User;

class CategorieProduitPolicy
{
    public function before(User $user, string $_ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    /**
     * Donnée de référence des écrans de service (menus, cartes) : tout
     * utilisateur connecté la lit. Les écritures gardent leurs permissions.
     */
    public function viewAny(User $_user): bool
    {
        return true;
    }

    public function view(User $user, CategorieProduit $_categorieProduit): bool
    {
        return $user->can('categorie-produit.view');
    }

    public function create(User $user): bool
    {
        return $user->can('categorie-produit.create');
    }

    public function update(User $user, CategorieProduit $_categorieProduit): bool
    {
        return $user->can('categorie-produit.update');
    }

    public function delete(User $user, CategorieProduit $_categorieProduit): bool
    {
        return $user->can('categorie-produit.delete');
    }
}
