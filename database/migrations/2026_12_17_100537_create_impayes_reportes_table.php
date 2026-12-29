<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Note servie non réglée, reportée à la fermeture d'une session sur la
 * suivante : le client (un résident, souvent) paiera plus tard.
 *
 * La note elle-même change de session à la reprise ; cette ligne garde la
 * trace de qui l'a reportée, depuis quelle session, pour quel montant et
 * pourquoi — c'est ce que lit le rapport de fermeture.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impayes_reportes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commande_client_id')->constrained('commandes_client')->restrictOnDelete();
            $table->foreignId('session_caisse_id')->constrained('sessions_caisse')->restrictOnDelete();
            // Renseignée à la reprise, à l'ouverture de la session suivante.
            $table->foreignId('session_reprise_id')->nullable()->constrained('sessions_caisse')->nullOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('montant', 12, 2);
            $table->text('motif');
            $table->timestamps();

            $table->index(['session_reprise_id', 'session_caisse_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impayes_reportes');
    }
};
