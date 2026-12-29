<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mode « Sur facture hébergement » : le repas s'ajoute à la facture du séjour,
 * que la réception encaissera. À ne pas confondre avec « Hébergement
 * (prépayé) », où le repas est déjà compris dans la formule.
 *
 * Simple marque pour l'instant : rien n'est transmis au logiciel
 * d'hébergement. Créé seulement là où l'hébergement existe déjà.
 */
return new class extends Migration
{
    private const string LIBELLE = 'Sur facture hébergement';

    public function up(): void
    {
        $modes = DB::table('modes_de_paiement');

        if ((clone $modes)->where('libelle', 'Hébergement (prépayé)')->doesntExist()
            || (clone $modes)->where('libelle', self::LIBELLE)->exists()) {
            return;
        }

        (clone $modes)->insert([
            'libelle' => self::LIBELLE,
            'compte_en_caisse' => false,
            'exige_appartement' => true,
            'ordre' => (int) (clone $modes)->max('ordre') + 1,
            'statut' => 'actif',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Un mode déjà utilisé porte des paiements : il reste. */
    public function down(): void
    {
        DB::table('modes_de_paiement')
            ->where('libelle', self::LIBELLE)
            ->whereNotExists(fn ($q) => $q->from('paiements')->whereColumn('paiements.mode_de_paiement_id', 'modes_de_paiement.id'))
            ->delete();
    }
};
