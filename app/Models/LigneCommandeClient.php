<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Statut;
use Database\Factories\LigneCommandeClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ligne d'une commande client. `prix_unitaire` est figé au prix de la carte au
 * moment de la vente ; `fiche_technique_id` est figé au déstockage (« servie »).
 */
class LigneCommandeClient extends Model
{
    /** @use HasFactory<LigneCommandeClientFactory> */
    use HasFactory;

    protected $table = 'lignes_commande_client';

    protected $fillable = [
        'commande_client_id',
        'produit_id',
        'est_menu',
        'ligne_menu_id',
        'menu_section_id',
        'menu_section_libelle',
        'fiche_technique_id',
        'quantite',
        'prix_unitaire',
        'commentaire',
        'statut',
    ];

    protected $attributes = [
        'statut' => Statut::Actif->value,
        'est_menu' => false,
    ];

    protected $casts = [
        'quantite' => 'integer',
        'est_menu' => 'boolean',
        'prix_unitaire' => 'decimal:2',
        'statut' => Statut::class,
        'envoyee_le' => 'datetime',
        'prete_le' => 'datetime',
        'servie_le' => 'datetime',
    ];

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeClient::class, 'commande_client_id');
    }

    /**
     * Le service de cuisine qui a produit cette ligne. Posé à l'envoi, jamais à
     * la création : une ligne au brouillon n'a été produite par personne. Nul
     * quand aucun service n'était ouvert — la salle n'attend pas la brigade.
     */
    public function sessionCuisine(): BelongsTo
    {
        return $this->belongsTo(SessionCuisine::class, 'session_cuisine_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function ficheTechnique(): BelongsTo
    {
        return $this->belongsTo(FicheTechnique::class);
    }

    /**
     * Ligne menu : porte le prix de la carte, ne part jamais en cuisine. Ses
     * plats sont des lignes enfants ({@see composants()}).
     */
    public function ligneMenu(): BelongsTo
    {
        return $this->belongsTo(self::class, 'ligne_menu_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function composants(): HasMany
    {
        return $this->hasMany(self::class, 'ligne_menu_id');
    }

    public function estLigneMenu(): bool
    {
        return $this->est_menu;
    }

    public function estComposantDeMenu(): bool
    {
        return $this->ligne_menu_id !== null;
    }

    /**
     * Pour une ligne menu : au moins un de ses plats actifs est parti en
     * cuisine — l'annuler a alors une conséquence et exige un motif.
     */
    public function aUnPlatEnvoye(): bool
    {
        return $this->composants()->where('statut', Statut::Actif->value)->whereNotNull('envoyee_le')->exists();
    }

    /**
     * Pour une ligne menu : au moins un de ses plats actifs est servi, donc
     * déstocké — l'annuler exige de dire ce que devient le stock.
     */
    public function aUnPlatServi(): bool
    {
        return $this->composants()->where('statut', Statut::Actif->value)->whereNotNull('servie_le')->exists();
    }

    /**
     * Libellé imprimé sur le bon de cuisine : un plat de menu y porte le nom
     * du menu, pour que le passe sache à quelle formule il appartient.
     */
    public function libelleCuisine(): string
    {
        $libelle = $this->produit?->libelle ?? 'Produit #'.$this->produit_id;
        $menu = $this->ligneMenu?->produit?->libelle;

        return $menu === null ? $libelle : "{$libelle} ({$menu})";
    }

    public function estActive(): bool
    {
        return $this->statut === Statut::Actif;
    }

    /**
     * Partie en cuisine. `envoyee_le` sert aussi d'identifiant de tour : les
     * lignes d'un même envoi partagent son horodatage.
     */
    public function estEnvoyee(): bool
    {
        return $this->envoyee_le !== null;
    }

    /**
     * Annoncée prête au pass par la cuisine, pas encore emportée.
     *
     * Signal de cuisine, donc RÉVERSIBLE : un plat annoncé trop tôt se dévalide.
     * C'est pour cela qu'aucun mouvement de stock n'y est accroché — ils
     * battraient au rythme des corrections du pass. Le stock ne bouge qu'au
     * service, voir {@see estServie()}.
     */
    public function estPrete(): bool
    {
        return $this->prete_le !== null;
    }

    /** Servie et déstockée. Empêche un second service de redéstocker. */
    public function estServie(): bool
    {
        return $this->servie_le !== null;
    }

    /**
     * Ligne encore au brouillon : jamais partie en cuisine, donc sans
     * conséquence — elle se retire sans motif d'annulation. Un menu l'est tant
     * qu'aucun de ses plats n'est parti.
     */
    public function estRetirableSansMotif(): bool
    {
        return $this->est_menu ? ! $this->aUnPlatEnvoye() : $this->envoyee_le === null;
    }

    /**
     * Retirer la ligne a une conséquence en cuisine : un motif est exigé.
     * Pour un menu, c'est le cas dès qu'un de ses plats est parti.
     */
    public function exigeUnMotif(): bool
    {
        return $this->est_menu ? $this->aUnPlatEnvoye() : $this->estEnvoyee();
    }

    /**
     * Du stock a déjà été déchargé : il faut dire s'il revient en stock ou
     * part en perte. Pour un menu, dès qu'un de ses plats est servi.
     */
    public function exigeUnSortDuStock(): bool
    {
        return $this->est_menu ? $this->aUnPlatServi() : $this->estServie();
    }
}
