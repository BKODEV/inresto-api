<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Source unique des permissions de l'application : nom technique → libellé humain,
 * groupé par module.
 *
 * - Le `PermissionSeeder` crée les permissions à partir de `allPermissionNames()`.
 * - L'endpoint `GET /permissions` expose `grouped()` pour l'écran de rôles.
 *
 * Les permissions sont définies ICI (dans le code) : l'administrateur les ASSIGNE
 * aux rôles, il n'en crée jamais.
 */
final class PermissionCatalog
{
    /**
     * @return array<string, array<string, string>> module → [permission => libellé]
     */
    public static function groups(): array
    {
        return [
            'Utilisateurs & Rôles' => [
                ...self::crud('utilisateur', 'les utilisateurs'),
                ...self::crud('role', 'les rôles'),
                // Lecture seule : le journal agrège des traces déjà écrites par
                // les modules (annulations, remises, encaissements, impressions).
                // Rien à créer ni modifier, donc pas de crud().
                'journal.view' => "Consulter le journal d'activité",
            ],
            'Configuration' => [
                // Ouvre la section Paramètres dans son ensemble, indépendamment
                // des permissions de chaque écran qu'elle contient. Permet au
                // super-admin de déléguer la configuration sans céder son rôle.
                'parametre.view' => 'Accéder à la section Paramètres',
                ...self::crud('site', 'les sites'),
                ...self::crud('parametre_etablissement', "les paramètres d'établissement"),
                ...self::crud('point-de-vente', 'les points de vente'),
                ...self::crud('caisse', 'les caisses'),
                ...self::crud('categorie-produit', 'les catégories de produits'),
                ...self::crud('categorie-matiere-premiere', 'les catégories de matières premières'),
                ...self::crud('unite-de-mesure', 'les unités de mesure'),
                ...self::crud('mode-de-paiement', 'les modes de paiement'),
            ],
            'Achats & Budget' => [
                ...self::crud('fournisseur', 'les fournisseurs'),
                ...self::crud('catalogue-fournisseur', 'les catalogues fournisseur'),
                ...self::crud('commande-fournisseur', 'les commandes fournisseur'),
                ...self::crud('reception', 'les réceptions'),
                ...self::crud('budget', 'les budgets'),
                ...self::crud('depense', 'les dépenses'),
            ],
            'Cuisine & Stock' => [
                ...self::crud('matiere-premiere', 'les matières premières'),
                // Convertit stock, PMP, fiches et catalogue : distincte de la
                // simple modification, à cause de son impact.
                'matiere-premiere.changer_unite' => "Changer l'unité de stockage d'une matière déjà utilisée",
                ...self::crud('sousrecette', 'les sous-recettes'),
                ...self::crud('fichetechnique', 'les fiches techniques'),
                ...self::crud('inventaire', 'les inventaires'),
                // Lecture seule : le stock est dérivé des mouvements, seul le
                // StockService l'écrit. Pas de CRUD, donc pas de crud().
                'stock.view' => "Consulter l'état du stock",
            ],
            'Salle & Vente' => [
                ...self::crud('carte', 'les cartes'),
                ...self::crud('produit', 'les produits'),
                ...self::crud('carte_produit', 'les produits des cartes'),
                ...self::crud('table', 'les tables de salle'),
                ...self::crud('session_caisse', 'les sessions de caisse'),
                'session_caisse.utiliser' => 'Utiliser une session de caisse',
                // Lire, en cours de service, ce que le tiroir DEVRAIT contenir.
                //
                // Volontairement séparée de `session_caisse.view`, et à ne jamais
                // donner au caissier : la règle « on ne souffle jamais le montant
                // attendu » protège l'acte de comptage. Un montant affiché se
                // recopie, et le rapprochement ne mesurerait plus que la capacité
                // du caissier à lire un écran. Le porteur de la session ouverte
                // est refusé par le code, même s'il porte cette permission.
                'session_caisse.consulter_theorique' => 'Consulter en cours de service ce que la caisse devrait contenir',
                ...self::crud('commande_client', 'les commandes client'),
                'commande_client.encaisser' => 'Encaisser une commande client',
                'commande_client.marquer_pret' => 'Annoncer un plat prêt au pass',
                // Réécrit une vente passée, même dans une caisse fermée : motif
                // obligatoire et trace avant/après. Dans aucun rôle par défaut.
                'commande_client.corriger' => 'Corriger ou annuler une vente passée, même sur une caisse fermée',
                ...self::crud('poste_cuisine', 'les postes de production'),
                // Le service de la brigade, distinct de celui du comptoir : la
                // cuisine ouvre à la mise en place et ferme après le nettoyage.
                'session_cuisine.view' => 'Consulter les services de cuisine',
                'session_cuisine.ouvrir' => 'Ouvrir un service de cuisine',
                'session_cuisine.fermer' => 'Fermer un service de cuisine',
                'session_caisse.forcer_fermeture' => 'Fermer une caisse sans que tout soit compté',
                // Soupape pour le résident qui paiera plus tard : la note passe
                // sur la session suivante au lieu de bloquer la fermeture. Dans
                // aucun rôle par défaut, la règle reste d'encaisser avant de fermer.
                'session_caisse.reporter_impayes' => 'Reporter les notes non réglées sur la session suivante',
                // Rattrapage de journées non saisies. Dans aucun rôle par défaut.
                'session_caisse.saisie_differee' => 'Ouvrir et fermer une session de caisse à des dates passées',
                // Réparer une ouverture par erreur. Seulement une session
                // ouverte où rien ne s'est passé : dans aucun rôle par défaut.
                'session_caisse.supprimer' => 'Supprimer une session de caisse ouverte par erreur',
                // Corrections : fermer en voyant le théorique, y compris sa
                // propre session. Dans aucun rôle par défaut, la fermeture
                // en garde la trace.
                'session_caisse.voir_theorique_fermeture' => 'Voir le théorique en fermant une session (corrections)',
                'versement.view' => 'Consulter les versements de caisse',
                'versement.create' => 'Sortir de l\'argent du tiroir (coffre, banque, direction)',
                'paiement.view' => 'Consulter les paiements',
                'paiement.create' => 'Enregistrer des paiements',
                // Volontairement absente de tous les rôles par défaut : c'est à
                // la direction de décider si un serveur suit ses propres
                // pourboires, et elle l'attribue ou la retire quand elle veut.
                'pourboire.suivre_les_siens' => 'Suivre ses propres pourboires',
                'remise.view' => 'Consulter les remises',
                'remise.create' => 'Appliquer des remises',
                'remise.autoriser_au_dela_seuil' => 'Autoriser une remise au-delà du seuil',
                'annulation.view' => 'Consulter les annulations',
                'annulation.create' => 'Annuler des commandes ou des lignes',
            ],
            'Pilotage / Reporting' => [
                'reporting.food_cost' => 'Reporting — food cost',
                'reporting.ventes' => 'Reporting — ventes',
                'reporting.stock' => 'Reporting — stock',
                'reporting.budget' => 'Reporting — budget',
                'reporting.dashboard' => 'Tableau de bord (synthèse transversale)',
                // Où en est l'argent : position des tiroirs, écarts cumulés,
                // impayés, coffre, ce qu'on doit aux fournisseurs. Distincte des
                // autres familles parce qu'elle ne parle pas de marge mais
                // d'encaisse, et que tout le monde n'a pas à la lire.
                'reporting.tresorerie' => 'Reporting — trésorerie (position, écarts, impayés)',
                'reporting.global' => 'Reporting — accès à tous les sites',
            ],
        ];
    }

    /**
     * Liste à plat de tous les noms de permission (pour le seeding).
     *
     * @return string[]
     */
    public static function allPermissionNames(): array
    {
        $names = [];

        foreach (self::groups() as $permissions) {
            foreach (array_keys($permissions) as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Catalogue groupé prêt pour l'API : [{module, permissions: [{name, libelle}]}].
     *
     * @return array<int, array{module: string, permissions: array<int, array{name: string, libelle: string}>}>
     */
    public static function grouped(): array
    {
        $result = [];

        foreach (self::groups() as $module => $permissions) {
            $entries = [];

            foreach ($permissions as $name => $libelle) {
                $entries[] = ['name' => $name, 'libelle' => $libelle];
            }

            $result[] = ['module' => $module, 'permissions' => $entries];
        }

        return $result;
    }

    public static function humanLabel(string $permission): string
    {
        foreach (self::groups() as $permissions) {
            if (isset($permissions[$permission])) {
                return $permissions[$permission];
            }
        }

        return $permission;
    }

    /**
     * Les 4 actions CRUD standard avec leur libellé humain.
     *
     * @return array<string, string>
     */
    private static function crud(string $feature, string $cible): array
    {
        return [
            "{$feature}.view" => "Consulter {$cible}",
            "{$feature}.create" => "Créer {$cible}",
            "{$feature}.update" => "Modifier {$cible}",
            "{$feature}.delete" => "Supprimer {$cible}",
        ];
    }
}
