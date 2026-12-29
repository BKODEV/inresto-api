<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trace des ventes corrigées après coup : qui, quand, pourquoi, et l'état
 * complet de la note avant et après. Rien ne s'y modifie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corrections_vente', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commande_client_id')->constrained('commandes_client')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 20);
            $table->text('motif');
            $table->json('avant');
            $table->json('apres')->nullable();
            // Faux quand un inventaire clôturé depuis la vente a déjà recalé le stock.
            $table->boolean('stock_ajuste')->default(true);
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corrections_vente');
    }
};
