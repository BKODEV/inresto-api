<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\MenuSectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Section d'un menu (« Entrée », « Plat »…) : le client y prend
 * `nombre_choix` plats parmi les produits proposés, un même plat pouvant être
 * pris plusieurs fois. Un seul produit proposé = section imposée.
 *
 * @property int $id
 * @property int $produit_id
 * @property string $libelle
 * @property int $ordre
 * @property int $nombre_choix
 */
class MenuSection extends Model
{
    /** @use HasFactory<MenuSectionFactory> */
    use HasFactory;

    protected $table = 'menu_sections';

    protected $fillable = [
        'produit_id',
        'libelle',
        'ordre',
        'nombre_choix',
    ];

    protected $attributes = [
        'ordre' => 0,
        'nombre_choix' => 1,
    ];

    protected $casts = [
        'ordre' => 'integer',
        'nombre_choix' => 'integer',
    ];

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Produit::class, 'produit_id');
    }

    public function propositions(): HasMany
    {
        return $this->hasMany(MenuSectionProduit::class)->orderBy('ordre')->orderBy('id');
    }

    public function estImposee(): bool
    {
        return $this->propositions->count() === 1;
    }
}
