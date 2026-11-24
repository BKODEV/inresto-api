<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un menu vendu = une ligne menu (qui porte le prix de la carte) et une ligne
 * enfant par plat choisi. Les enfants suivent le circuit ordinaire d'un plat :
 * bon de cuisine, prêt, servi, déstockage par leur fiche. Leur prix est le
 * supplément du choix (0 le plus souvent).
 *
 * `est_menu` marque la ligne menu : elle ne part jamais en cuisine, son état
 * se lit sur ses plats.
 *
 * `menu_section_libelle` fige le nom de la section : la composition du menu
 * peut changer après la vente, l'historique doit rester lisible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lignes_commande_client', function (Blueprint $table): void {
            $table->boolean('est_menu')->default(false)->after('produit_id');
            $table->foreignId('ligne_menu_id')->nullable()->after('est_menu')
                ->constrained('lignes_commande_client')->cascadeOnDelete();
            $table->foreignId('menu_section_id')->nullable()->after('ligne_menu_id')
                ->constrained('menu_sections')->nullOnDelete();
            $table->string('menu_section_libelle')->nullable()->after('menu_section_id');
        });
    }

    public function down(): void
    {
        Schema::table('lignes_commande_client', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('menu_section_id');
            $table->dropConstrainedForeignId('ligne_menu_id');
            $table->dropColumn(['menu_section_libelle', 'est_menu']);
        });
    }
};
