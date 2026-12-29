<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Session de caisse en saisie différée : le rattrapage, a posteriori, d'une
 * journée qui n'a pas été saisie à temps.
 *
 * Elle couvre un intervalle PASSÉ et vit à côté de la session du jour : la
 * règle « une seule session ouverte par caisse » ne compte donc que les
 * sessions ordinaires. Une seule saisie différée ouverte par caisse à la fois,
 * en revanche, pour qu'on sache toujours dans quelle journée on saisit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table): void {
            $table->boolean('saisie_differee')->default(false)->after('statut');
        });

        DB::statement('DROP INDEX IF EXISTS sessions_caisse_une_ouverte_par_caisse');
        DB::statement(
            "CREATE UNIQUE INDEX sessions_caisse_une_ouverte_par_caisse
             ON sessions_caisse (caisse_id) WHERE statut = 'ouverte' AND NOT saisie_differee"
        );
        DB::statement(
            "CREATE UNIQUE INDEX sessions_caisse_une_differee_par_caisse
             ON sessions_caisse (caisse_id) WHERE statut = 'ouverte' AND saisie_differee"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS sessions_caisse_une_differee_par_caisse');
        DB::statement('DROP INDEX IF EXISTS sessions_caisse_une_ouverte_par_caisse');

        Schema::table('sessions_caisse', function (Blueprint $table): void {
            $table->dropColumn('saisie_differee');
        });

        DB::statement(
            "CREATE UNIQUE INDEX sessions_caisse_une_ouverte_par_caisse
             ON sessions_caisse (caisse_id) WHERE statut = 'ouverte'"
        );
    }
};
