<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Changement d'unité de stockage d'une matière, avec son facteur de conversion
 * (1 ancienne unité = facteur nouvelles unités). Immuable.
 */
class ChangementUniteMatiere extends Model
{
    protected $table = 'changements_unite_matiere';

    public const UPDATED_AT = null;

    protected $fillable = [
        'matiere_premiere_id',
        'user_id',
        'ancienne_unite_id',
        'nouvelle_unite_id',
        'facteur',
    ];

    protected $casts = [
        'facteur' => 'decimal:6',
    ];

    public function matiere(): BelongsTo
    {
        return $this->belongsTo(MatierePremiere::class, 'matiere_premiere_id');
    }

    public function ancienneUnite(): BelongsTo
    {
        return $this->belongsTo(UniteDeMesure::class, 'ancienne_unite_id');
    }

    public function nouvelleUnite(): BelongsTo
    {
        return $this->belongsTo(UniteDeMesure::class, 'nouvelle_unite_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
