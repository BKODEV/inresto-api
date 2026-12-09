<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Trace des changements d'unité de stockage d'une matière déjà utilisée :
     * l'historique (mouvements, réceptions, inventaires clôturés) reste dans
     * l'ancienne unité, cette table dit à partir de quand et avec quel facteur.
     */
    public function up(): void
    {
        Schema::create('changements_unite_matiere', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matiere_premiere_id')->constrained('matieres_premieres')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ancienne_unite_id')->constrained('unites_de_mesure')->restrictOnDelete();
            $table->foreignId('nouvelle_unite_id')->constrained('unites_de_mesure')->restrictOnDelete();
            // 1 ancienne unité = facteur nouvelles unités.
            $table->decimal('facteur', 14, 6);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['matiere_premiere_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('changements_unite_matiere');
    }
};
