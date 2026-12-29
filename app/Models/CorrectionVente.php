<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\CorrectionVenteService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trace d'une vente corrigée ou annulée après son service.
 * Écrite par {@see CorrectionVenteService}, jamais modifiée ensuite.
 */
class CorrectionVente extends Model
{
    public const CORRECTION = 'correction';

    public const ANNULATION = 'annulation';

    protected $table = 'corrections_vente';

    protected $fillable = [
        'commande_client_id',
        'user_id',
        'type',
        'motif',
        'avant',
        'apres',
        'stock_ajuste',
    ];

    protected $casts = [
        'avant' => 'array',
        'apres' => 'array',
        'stock_ajuste' => 'boolean',
    ];

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeClient::class, 'commande_client_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
