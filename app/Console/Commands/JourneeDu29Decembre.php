<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Statut;
use App\Models\Caisse;
use App\Models\CommandeClient;
use App\Models\LigneCommandeClient;
use App\Models\ModeDePaiement;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\SessionCaisse;
use App\Models\TableSalle;
use App\Models\User;
use App\Services\CommandeClientService;
use App\Services\PaiementService;
use App\Services\SessionCaisseService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Rétablit la journée de caisse du 29/12/2026 de Marcory, perdue avec la base
 * de production, d'après les reçus imprimés et le rapport de fermeture #43.
 *
 * La session retrouve sa caisse, ses heures, son comptage et son impayé
 * reporté : la prochaine ouverture de la caisse reprend la note #409. Le reçu
 * #408 n'est pas repris : même appartement, même commande que le #412, et le
 * rapport (4 notes encaissées, 27 500, 12 500 en espèces) n'en compte qu'un.
 *
 * Idempotente : ne fait rien dès qu'une session de la caisse recoupe ces
 * heures. Sans caisse principale à Marcory, elle ne fait rien.
 */
#[Signature('inresto:journee-29-decembre')]
#[Description('Rétablit la journée de caisse du 29/12/2026 de Marcory d\'après les reçus.')]
class JourneeDu29Decembre extends Command
{
    private const OUVERTURE = '2026-12-29 14:18:00';

    private const FERMETURE = '2026-12-29 15:26:00';

    private const ESPECES = 'Espèces';

    private const HEBERGEMENT = 'Hébergement (prépayé)';

    /** @var array<string, float> montants comptés à la fermeture, zéro pour les autres modes */
    private const COMPTES = [self::ESPECES => 12500.0, self::HEBERGEMENT => 15000.0];

    /**
     * Une entrée par reçu, sous son numéro imprimé.
     *
     * @var array<int, array{heure: string, table: string, appartement: string|null, produit: string, quantite: int, prix: float, paiements: array<string, array{montant: float, recu?: float}>}>
     */
    private const RECUS = [
        406 => ['heure' => '14:20', 'table' => 'T06', 'appartement' => '1b', 'produit' => 'Formule classique', 'quantite' => 1, 'prix' => 5000.0, 'paiements' => [self::HEBERGEMENT => ['montant' => 5000.0]]],
        409 => ['heure' => '14:53', 'table' => 'T10', 'appartement' => '2a', 'produit' => 'Formule classique', 'quantite' => 2, 'prix' => 5000.0, 'paiements' => [self::HEBERGEMENT => ['montant' => 5000.0]]],
        410 => ['heure' => '14:56', 'table' => 'T03', 'appartement' => '6b1', 'produit' => 'Formule gourmande', 'quantite' => 1, 'prix' => 7500.0, 'paiements' => [self::HEBERGEMENT => ['montant' => 5000.0], self::ESPECES => ['montant' => 2500.0]]],
        411 => ['heure' => '15:01', 'table' => 'T09', 'appartement' => null, 'produit' => 'Formule classique', 'quantite' => 1, 'prix' => 5000.0, 'paiements' => [self::ESPECES => ['montant' => 5000.0, 'recu' => 5000.0]]],
        412 => ['heure' => '15:04', 'table' => 'T02', 'appartement' => '7a1', 'produit' => 'Formule classique', 'quantite' => 2, 'prix' => 5000.0, 'paiements' => [self::HEBERGEMENT => ['montant' => 5000.0], self::ESPECES => ['montant' => 5000.0, 'recu' => 10000.0]]],
    ];

    public function handle(SessionCaisseService $sessions, CommandeClientService $commandes, PaiementService $paiements): int
    {
        $caisse = Caisse::query()
            ->where('libelle', 'Caisse principale')
            ->whereHas('pointDeVente.site', fn (Builder $site) => $site
                ->whereRaw('lower(nom) like ?', ['%marcory%']))
            ->first();

        if ($caisse === null) {
            $this->info('Pas de caisse principale à Marcory : rien à faire.');

            return self::SUCCESS;
        }

        $dejaLa = SessionCaisse::query()
            ->where('caisse_id', $caisse->id)
            ->where('ouvert_le', '<=', self::FERMETURE)
            ->where(fn (Builder $q) => $q->whereNull('ferme_le')->orWhere('ferme_le', '>=', self::OUVERTURE))
            ->exists();

        if ($dejaLa) {
            $this->info('La journée du 29/12/2026 est déjà enregistrée : rien à faire.');

            return self::SUCCESS;
        }

        $horloge = Carbon::getTestNow();

        try {
            $session = DB::transaction(fn (): SessionCaisse => $this->retablir($caisse, $sessions, $commandes, $paiements));
        } catch (Throwable $e) {
            $this->error("Rien n'a été enregistré : {$e->getMessage()}");

            return self::FAILURE;
        } finally {
            Carbon::setTestNow($horloge);
        }

        $this->info("Journée du 29/12/2026 rétablie (session #{$session->id}) : ".count(self::RECUS).' notes.');

        return self::SUCCESS;
    }

    private function retablir(Caisse $caisse, SessionCaisseService $sessions, CommandeClientService $commandes, PaiementService $paiements): SessionCaisse
    {
        $caissiere = User::query()->whereRaw('upper(nom) = ?', ['BLE'])->first()
            ?? throw new RuntimeException('utilisateur BLE introuvable.');
        $modes = ModeDePaiement::query()->whereIn('libelle', array_keys(self::COMPTES))->pluck('id', 'libelle');
        $tables = TableSalle::query()
            ->where('point_de_vente_id', $caisse->point_de_vente_id)
            ->whereIn('numero', array_column(self::RECUS, 'table'))
            ->get()->keyBy('numero');
        $statuts = $tables->map(fn (TableSalle $table) => $table->statut);

        // Les numéros des reçus ne sont repris que s'ils sont tous libres.
        $numerosLibres = (int) CommandeClient::query()->max('id') < array_key_first(self::RECUS);

        Carbon::setTestNow(self::OUVERTURE);
        $session = $sessions->ouvrir(['caisse_id' => $caisse->id, 'fonds_initial' => 0], $caissiere->id);

        foreach (self::RECUS as $numero => $recu) {
            Carbon::setTestNow("2026-12-29 {$recu['heure']}:00");

            $table = $tables->get($recu['table']) ?? throw new RuntimeException("table {$recu['table']} introuvable.");
            $produit = Produit::query()->where('libelle', $recu['produit'])->first()
                ?? throw new RuntimeException("produit « {$recu['produit']} » introuvable.");

            $commande = new CommandeClient([
                'table_id' => $table->id,
                'table_numero' => $table->numero,
                'session_caisse_id' => $session->id,
                'appartement_nom' => $recu['appartement'],
                'notes' => "Ressaisie d'après le reçu n° {$numero}",
            ]);
            if ($numerosLibres) {
                $commande->id = $numero;
            }
            $commande->user_id = $caissiere->id;
            $commande->date_heure = now();
            $commande->montant_total = $recu['quantite'] * $recu['prix'];
            $commande->save();

            $ligne = new LigneCommandeClient([
                'produit_id' => $produit->id,
                'quantite' => $recu['quantite'],
                'prix_unitaire' => $recu['prix'],
                'statut' => Statut::Actif->value,
            ]);
            $ligne->envoyee_le = now();
            $commande->lignes()->save($ligne);

            $commandes->servir($commande, $caissiere->id);

            // Date remplie par la base (CURRENT_TIMESTAMP) : calée sur la vente.
            MouvementStock::query()
                ->where('reference_type', $ligne->getMorphClass())
                ->where('reference_id', $ligne->id)
                ->update(['date_mouvement' => now(), 'created_at' => now()]);

            foreach ($recu['paiements'] as $libelle => $paiement) {
                $paiements->ajouter($commande->fresh(), [
                    'mode_de_paiement_id' => $modes[$libelle] ?? throw new RuntimeException("mode « {$libelle} » introuvable."),
                    'montant' => $paiement['montant'],
                    'montant_recu' => $paiement['recu'] ?? null,
                ], $caissiere->id);
            }

            $commande = $commande->fresh();
            if ($commande->resteAPayer() <= 0) {
                $commandes->encaisser($commande, $caissiere->id);
            }
        }

        if ($numerosLibres && DB::getDriverName() === 'pgsql') {
            DB::statement("select setval(pg_get_serial_sequence('commandes_client', 'id'), (select max(id) from commandes_client))");
        }

        // La salle d'aujourd'hui n'a pas à changer pour un service déjà fini.
        foreach ($tables as $numero => $table) {
            TableSalle::query()->whereKey($table->id)->update(['statut' => $statuts[$numero]]);
        }

        Carbon::setTestNow(self::FERMETURE);

        return $sessions->fermer($session->fresh(), [
            'rapprochements' => collect($session->fresh()->theoriqueParMode())
                ->map(fn (array $ligne): array => [
                    'mode_de_paiement_id' => $ligne['mode']->id,
                    'montant_constate' => self::COMPTES[$ligne['mode']->libelle] ?? 0,
                ])->values()->all(),
            'reporter_impayes' => true,
            'motif_report' => 'ras',
            'notes' => 'Session #43 rétablie d\'après les reçus et le rapport de fermeture',
        ], $caissiere->id);
    }
}
