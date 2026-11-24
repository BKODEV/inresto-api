<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\MenuSectionProduitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Produit proposé dans une section de menu, avec son supplément éventuel
 * (ajouté au prix du menu quand il est choisi).
 *
 * @property int $id
 * @property int $menu_section_id
 * @property int $produit_id
 * @property string $supplement
 * @property int $ordre
 */
class MenuSectionProduit extends Model
{
    /** @use HasFactory<MenuSectionProduitFactory> */
    use HasFactory;

    protected $table = 'menu_section_produits';

    protected $fillable = [
        'menu_section_id',
        'produit_id',
        'supplement',
        'ordre',
    ];

    protected $attributes = [
        'supplement' => 0,
        'ordre' => 0,
    ];

    protected $casts = [
        'supplement' => 'decimal:2',
        'ordre' => 'integer',
    ];

    public function section(): BelongsTo
    {
        return $this->belongsTo(MenuSection::class, 'menu_section_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }
}
