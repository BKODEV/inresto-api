<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trace d'une fermeture faite théorique sous les yeux : une correction ou un
 * rattrapage, pas un comptage à l'aveugle. Le rapport de fermeture l'affiche
 * pour qu'on ne confonde jamais les deux.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->boolean('fermeture_theorique_visible')->default(false)->after('saisie_differee');
        });
    }

    public function down(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->dropColumn('fermeture_theorique_visible');
        });
    }
};
