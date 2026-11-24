<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composition d'un menu (produit `est_menu`) : ses sections, dans l'ordre où
 * le client les choisit — « Entrée », « Plat », « Dessert ».
 *
 * `nombre_choix` : combien de plats le client prend dans la section (« 2
 * accompagnements au choix »). Une section qui ne propose qu'un produit est
 * imposée : ce produit est pris d'office.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_sections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('produit_id')->constrained('produits')->cascadeOnDelete();
            $table->string('libelle');
            $table->unsignedInteger('ordre')->default(0);
            $table->unsignedSmallInteger('nombre_choix')->default(1);
            $table->timestamps();

            $table->index(['produit_id', 'ordre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_sections');
    }
};
