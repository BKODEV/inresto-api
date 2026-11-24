<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produits proposés dans une section de menu. Ce sont des produits du
 * catalogue : c'est leur fiche technique qui déstocke quand le menu est servi.
 *
 * `supplement` s'ajoute au prix du menu quand ce produit est choisi (0 par
 * défaut). Il vaut pour toutes les cartes ; le prix du menu, lui, est sur la
 * carte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_section_produits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('menu_section_id')->constrained('menu_sections')->cascadeOnDelete();
            $table->foreignId('produit_id')->constrained('produits')->restrictOnDelete();
            $table->decimal('supplement', 10, 2)->default(0);
            $table->unsignedInteger('ordre')->default(0);
            $table->timestamps();

            $table->unique(['menu_section_id', 'produit_id']);
            $table->index('produit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_section_produits');
    }
};
