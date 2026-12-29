<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\SessionCaisseService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trace d'une note servie non réglée, reportée à la fermeture sur la session
 * suivante. Voir {@see SessionCaisseService::fermer()}.
 */
class ImpayeReporte extends Model
{
    protected $table = 'impayes_reportes';

    protected $fillable = [
        'commande_client_id',
        'session_caisse_id',
        'session_reprise_id',
        'user_id',
        'montant',
        'motif',
    ];

    protected $casts = [
        'montant' => 'decimal:2',
    ];

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeClient::class, 'commande_client_id');
    }

    /** Session dont la fermeture a reporté la note. */
    public function session(): BelongsTo
    {
        return $this->belongsTo(SessionCaisse::class, 'session_caisse_id');
    }

    /** Session qui a repris la note, une fois ouverte. */
    public function sessionReprise(): BelongsTo
    {
        return $this->belongsTo(SessionCaisse::class, 'session_reprise_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
