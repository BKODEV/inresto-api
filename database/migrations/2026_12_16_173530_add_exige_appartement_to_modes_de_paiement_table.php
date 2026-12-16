<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un mode de paiement peut exiger l'appartement du client : c'est le cas du
 * règlement « compris dans l'hébergement », où le restaurant n'encaisse rien et
 * doit pouvoir dire à la réception quel séjour facturer. Sans appartement, la
 * note n'est plus rapprochable.
 *
 * Le mode « Hébergement (prépayé) », créé par l'import des ventes différées,
 * est le seul connu à ce jour : il est coché ici. Les autres se règlent dans
 * Paramètres → Modes de paiement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modes_de_paiement', function (Blueprint $table): void {
            $table->boolean('exige_appartement')->default(false)->after('compte_en_caisse');
        });

        DB::table('modes_de_paiement')
            ->where('libelle', 'Hébergement (prépayé)')
            ->update(['exige_appartement' => true]);
    }

    public function down(): void
    {
        Schema::table('modes_de_paiement', function (Blueprint $table): void {
            $table->dropColumn('exige_appartement');
        });
    }
};
