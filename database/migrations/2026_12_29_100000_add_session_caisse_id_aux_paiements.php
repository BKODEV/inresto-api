<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session dont le tiroir a reçu l'argent, quand ce n'est pas celle de la note.
 *
 * Null dans le cas courant : le paiement appartient à la session de sa note.
 * Renseignée quand un impayé d'une session fermée se règle plus tard : la vente
 * reste à son jour, l'argent entre dans la caisse du jour du règlement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paiements', function (Blueprint $table): void {
            $table->foreignId('session_caisse_id')->nullable()->constrained('sessions_caisse')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('paiements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('session_caisse_id');
        });
    }
};
