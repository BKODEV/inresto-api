<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CommandeClient;
use App\Models\User;

class CommandeClientPolicy
{
    public function before(User $user, string $_ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->can('commande_client.view');
    }

    public function view(User $user, CommandeClient $_commande): bool
    {
        return $user->can('commande_client.view');
    }

    public function create(User $user): bool
    {
        return $user->can('commande_client.create');
    }

    /**
     * Couvre l'ajout de lignes et les transitions (envoi cuisine, service).
     */
    public function update(User $user, CommandeClient $_commande): bool
    {
        return $user->can('commande_client.update');
    }

    public function delete(User $user, CommandeClient $_commande): bool
    {
        return $user->can('commande_client.delete');
    }

    /**
     * Annoncer un plat prêt au pass, et dévalider l'annonce.
     *
     * Volontairement distincte d'`update` : c'est elle qui permet un rôle cuisine
     * qui annonce sans pouvoir toucher aux notes, ni servir, ni encaisser.
     */
    public function marquerPret(User $user, CommandeClient $_commande): bool
    {
        return $user->can('commande_client.marquer_pret');
    }

    /** Réécrire une vente passée, sur un site de son périmètre. */
    public function corriger(User $user, CommandeClient $commande): bool
    {
        return $user->can('commande_client.corriger') && $this->surSonSite($user, $commande);
    }

    /** Encaisser plus tard un impayé resté dans une session fermée. */
    public function reglerImpaye(User $user, CommandeClient $commande): bool
    {
        return $user->can('commande_client.encaisser')
            && $user->can('paiement.create')
            && $this->surSonSite($user, $commande);
    }

    private function surSonSite(User $user, CommandeClient $commande): bool
    {
        return $user->appartientAuSite($commande->table?->pointDeVente?->site_id);
    }

    public function encaisser(User $user, CommandeClient $_commande): bool
    {
        return $user->can('commande_client.encaisser');
    }
}
