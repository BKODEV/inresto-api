<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatutCommandeClient;
use App\Enums\StatutInventaire;
use App\Enums\StatutSessionCaisse;
use App\Enums\StatutTable;
use App\Exceptions\SessionCaisseException;
use App\Http\Middleware\HorlogeSaisieDifferee;
use App\Models\Caisse;
use App\Models\CommandeClient;
use App\Models\ImpayeReporte;
use App\Models\Inventaire;
use App\Models\ModeDePaiement;
use App\Models\Paiement;
use App\Models\SessionCaisse;
use App\Policies\SessionCaissePolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cycle de vie d'une session de caisse : ouverture (une seule ouverte par
 * caisse) et fermeture (rapprochement réel/théorique, calcul de l'écart).
 *
 * `montant_theorique` agrège `fonds_initial + Σ paiements EN TIROIR de la
 * session`, via {@see SessionCaisse::montantEnCaisse()}. Seuls les modes marqués
 * `compte_en_caisse` y entrent : `montant_reel` est ce que le caissier a
 * physiquement compté, et un virement n'y figure pas.
 *
 * Le rapprochement suppose toujours que la saisie a lieu au moment où l'argent
 * est remis — un paiement enregistré compte immédiatement comme en tiroir.
 *
 * PÉRIMÈTRE : une session appartient au SITE de son tiroir, remonté via
 * caisse → point de vente et croisé avec le pivot `user_site`.
 *
 * Le contrôle a longtemps été jugé « non requis pour ouvrir/fermer » — il ne
 * valait que pour l'usage d'une session en salle
 * ({@see CommandeClientService::assertPeutUtiliserSession()}). C'était une
 * asymétrie, pas une décision : le serveur qui posait une note était borné
 * pendant que le caissier qui ouvre le tiroir, le compte et le vide ne l'était
 * pas. Un montant théorique, un écart et un motif de forçage se lisaient donc
 * d'un site à l'autre, et un versement s'y enregistrait.
 *
 * Il est désormais porté par {@see SessionCaissePolicy} et par
 * le filtrage de l'index, et non par ce service : ouvrir et fermer restent des
 * gestes, l'autorisation se décide avant eux.
 */
class SessionCaisseService
{
    /**
     * Ouvre une session sur une caisse. Refuse (409) si une session ouverte
     * existe déjà pour cette caisse. La vérification est verrouillée
     * (lockForUpdate) et doublée d'un index unique partiel en base.
     *
     * @param  array{caisse_id: int, fonds_initial?: float|string|null}  $data
     *
     * @throws SessionCaisseException
     */
    public function ouvrir(array $data, string $userId): SessionCaisse
    {
        $caisseId = (int) $data['caisse_id'];

        return DB::transaction(function () use ($caisseId, $data, $userId): SessionCaisse {
            // Une saisie différée vit à côté de la session du jour : seule une
            // session ordinaire occupe la caisse.
            $dejaOuverte = SessionCaisse::query()
                ->where('caisse_id', $caisseId)
                ->where('statut', StatutSessionCaisse::Ouverte->value)
                ->where('saisie_differee', false)
                ->lockForUpdate()
                ->exists();

            if ($dejaOuverte) {
                throw SessionCaisseException::dejaOuvertePourLaCaisse($caisseId);
            }

            $session = new SessionCaisse([
                'caisse_id' => $caisseId,
                'fonds_initial' => $data['fonds_initial'] ?? 0,
            ]);
            $session->user_id = $userId;
            $session->statut = StatutSessionCaisse::Ouverte;
            $session->ouvert_le = now();
            $session->ecart_ouverture = $this->ecartDeTransition($caisseId, (float) $session->fonds_initial);
            $session->save();

            $this->reporterNotesEnCours($caisseId, $session);
            $this->reprendreImpayes($session);

            return $session->load(['caisse.pointDeVente.site', 'user']);
        });
    }

    /**
     * Ouvre une session de rattrapage sur un intervalle passé.
     *
     * Elle commence à `ouvert_le`, choisi dans le passé (au plus
     * `inresto.saisie_differee.jours_max` jours), et vit à côté de la session
     * du jour. Tout ce qui s'y saisit est daté à cette ouverture (voir
     * {@see HorlogeSaisieDifferee}).
     *
     * Refusée si le début tombe dans une autre session de la caisse, si une
     * saisie différée y est déjà ouverte, ou si un inventaire du site a été
     * clôturé à cette date ou après : des ventes antérieures fausseraient un
     * stock déjà compté.
     *
     * @param  array{caisse_id: int, ouvert_le: string, fonds_initial?: float|string|null, notes?: string|null}  $data
     *
     * @throws SessionCaisseException
     */
    public function ouvrirDifferee(array $data, string $userId): SessionCaisse
    {
        $caisse = Caisse::query()->with('pointDeVente')->findOrFail((int) $data['caisse_id']);
        $debut = Carbon::parse($data['ouvert_le']);

        return DB::transaction(function () use ($caisse, $debut, $data, $userId): SessionCaisse {
            $dejaOuverte = SessionCaisse::query()
                ->where('caisse_id', $caisse->id)
                ->where('statut', StatutSessionCaisse::Ouverte->value)
                ->where('saisie_differee', true)
                ->lockForUpdate()
                ->exists();

            if ($dejaOuverte) {
                throw SessionCaisseException::differeeDejaOuverte($caisse->id);
            }

            $this->assertSansChevauchement($caisse->id, $debut, $debut, null);
            $this->assertAvantInventaireCloture((int) $caisse->pointDeVente->site_id, $debut);

            $session = new SessionCaisse([
                'caisse_id' => $caisse->id,
                'fonds_initial' => $data['fonds_initial'] ?? 0,
                'notes' => $data['notes'] ?? null,
            ]);
            $session->user_id = $userId;
            $session->statut = StatutSessionCaisse::Ouverte;
            $session->saisie_differee = true;
            $session->ouvert_le = $debut;
            $session->save();

            return $session->load(['caisse.pointDeVente.site', 'user']);
        });
    }

    /**
     * Une période n'a qu'une session par caisse : [debut, fin] ne doit
     * recouper aucune autre session, une session encore ouverte occupant
     * jusqu'à maintenant.
     *
     * @throws SessionCaisseException
     */
    private function assertSansChevauchement(int $caisseId, Carbon $debut, Carbon $fin, ?int $sauf): void
    {
        $chevauche = SessionCaisse::query()
            ->where('caisse_id', $caisseId)
            ->when($sauf !== null, fn ($query) => $query->whereKeyNot($sauf))
            ->where('ouvert_le', '<=', $fin)
            ->where(fn ($query) => $query
                ->where('ferme_le', '>=', $debut)
                // Ouverte : occupe jusqu'à maintenant. Une saisie différée
                // encore ouverte n'a pas de fin connue, elle couvre au moins
                // son instant d'ouverture.
                ->orWhere(fn ($ouverte) => $ouverte
                    ->whereNull('ferme_le')
                    ->where(fn ($q) => $q
                        ->where('saisie_differee', false)
                        ->orWhere('ouvert_le', '>=', $debut))))
            ->exists();

        if ($chevauche) {
            throw SessionCaisseException::chevauchement($caisseId);
        }
    }

    /** @throws SessionCaisseException */
    private function assertAvantInventaireCloture(int $siteId, Carbon $debut): void
    {
        $inventaire = Inventaire::query()
            ->where('site_id', $siteId)
            ->where('statut', StatutInventaire::Cloture->value)
            ->whereDate('date_inventaire', '>=', $debut->toDateString())
            ->orderByDesc('date_inventaire')
            ->first();

        if ($inventaire !== null) {
            throw SessionCaisseException::inventaireCloture($inventaire->date_inventaire->format('d/m/Y'));
        }
    }

    /**
     * Reprend, à l'ouverture d'une session ordinaire, les impayés reportés par
     * une caisse du même point de vente : le client paiera ici, son argent
     * entrera dans CE tiroir.
     */
    private function reprendreImpayes(SessionCaisse $nouvelle): void
    {
        $nouvelle->loadMissing('caisse');

        $enAttente = ImpayeReporte::query()
            ->whereNull('session_reprise_id')
            ->whereHas('session.caisse', fn ($caisse) => $caisse->where('point_de_vente_id', $nouvelle->caisse->point_de_vente_id))
            ->lockForUpdate()
            ->get();

        foreach ($enAttente as $impaye) {
            CommandeClient::query()
                ->whereKey($impaye->commande_client_id)
                ->where('statut', StatutCommandeClient::Servie->value)
                ->update(['session_caisse_id' => $nouvelle->id]);

            $impaye->session_reprise_id = $nouvelle->id;
            $impaye->save();
        }
    }

    /**
     * Ce que la session a en caisse à l'instant t, contenant par contenant.
     *
     * Aucun calcul neuf : on projette {@see SessionCaisse::theoriqueParMode()},
     * qui sert déjà à figer les rapprochements à la fermeture. Le chiffre était
     * donc là depuis le début, simplement inatteignable tant que la caisse
     * tournait.
     *
     * Les pourboires sont montrés à part : ils sont physiquement dans le tiroir
     * et comptent dans le théorique, mais ils n'appartiennent pas à
     * l'établissement. Sur X en caisse, Y est dû aux serveurs — une position de
     * trésorerie qui tairait cette dette annoncerait plus d'argent qu'il n'y en a.
     *
     * @return array<string, mixed>
     */
    public function position(SessionCaisse $session): array
    {
        $lignes = $session->theoriqueParMode();

        $enTiroir = 0.0;
        $horsTiroir = 0.0;
        $contenants = [];

        foreach ($lignes as $ligne) {
            $mode = $ligne['mode'];
            $theorique = (float) $ligne['theorique'];

            $mode->compte_en_caisse
                ? $enTiroir += $theorique
                : $horsTiroir += $theorique;

            $contenants[] = [
                'mode_de_paiement_id' => $mode->id,
                'mode' => $mode->libelle,
                'compte_en_caisse' => (bool) $mode->compte_en_caisse,
                'theorique' => round($theorique, 2),
            ];
        }

        $fondsInitial = (float) $session->fonds_initial;
        $verseEnService = $session->montantVerseEnService();

        // `theoriqueParMode()` rattache le fonds initial (moins les versements)
        // au PREMIER mode en tiroir. S'il n'existe aucun mode actif en tiroir, ce
        // porteur est null et le fonds disparaît de la ventilation — alors que
        // fermer() le garde dans `montant_theorique`. On l'expose plutôt que de
        // rendre un total et des lignes qui ne tombent pas d'accord.
        $ventile = $this->existeUnModeEnTiroir($lignes);

        return [
            'session_caisse_id' => $session->id,
            'caisse' => $session->caisse?->libelle,
            'ouverte' => $session->estOuverte(),
            'fonds_initial' => round($fondsInitial, 2),
            'versements_en_service' => round($verseEnService, 2),
            'contenants' => $contenants,
            'total_en_tiroir' => round($ventile ? $enTiroir : $enTiroir + $fondsInitial - $verseEnService, 2),
            'total_hors_tiroir' => round($horsTiroir, 2),
            // Non nul seulement dans le cas dégradé ci-dessus : aucun contenant
            // ne peut porter le fonds, il flotte donc hors ventilation.
            'fonds_non_ventile' => $ventile ? 0.0 : round($fondsInitial - $verseEnService, 2),
            'pourboires_dus' => [
                'total' => $session->totalPourboires(),
                'par_serveur' => $session->pourboiresParServeur(),
            ],
        ];
    }

    /**
     * Existe-t-il un contenant capable de porter le fonds initial ?
     *
     * @param  array<int, array{mode: ModeDePaiement, theorique: float}>  $lignes
     */
    private function existeUnModeEnTiroir(array $lignes): bool
    {
        foreach ($lignes as $ligne) {
            if ($ligne['mode']->compte_en_caisse) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse une fermeture qui laisse un contenant sans compte.
     *
     * Chaque mode accepté correspond à un endroit vérifiable le soir même : on
     * compte le tiroir, on lit le ticket du terminal. Un mode qu'on ne saurait
     * pas contrôler n'a pas à rester actif — il se désactive dans les
     * paramètres, et disparaît alors de la fermeture.
     *
     * Zéro est un compte valide et attendu ; c'est l'absence de saisie qui est
     * refusée.
     *
     * @param  array<int, array{mode_de_paiement_id: int, montant_constate?: float|string|null}>  $declares
     *
     * @throws SessionCaisseException
     */
    private function assertTousLesContenantsComptes(SessionCaisse $session, array $declares): void
    {
        $comptes = collect($declares)
            ->filter(fn (array $ligne): bool => ($ligne['montant_constate'] ?? null) !== null)
            ->pluck('mode_de_paiement_id')
            ->all();

        $manquants = collect($session->theoriqueParMode())
            ->reject(fn (array $ligne): bool => in_array($ligne['mode']->id, $comptes, true))
            ->map(fn (array $ligne): string => $ligne['mode']->libelle)
            ->all();

        if ($manquants !== []) {
            throw SessionCaisseException::rapprochementIncomplet($manquants);
        }
    }

    /**
     * Fige un rapprochement par mode de paiement actif, et renvoie le total
     * constaté dans le TIROIR — ou null si personne n'y a rien compté.
     *
     * Le théorique de chaque contenant est gelé ici : un rapprochement est une
     * pièce d'audit, il ne se recalcule pas après coup.
     *
     * @param  array<int, array{mode_de_paiement_id: int, montant_constate?: float|string|null}>  $declares
     */
    private function figerRapprochements(SessionCaisse $session, array $declares): ?float
    {
        $parMode = collect($declares)->keyBy('mode_de_paiement_id');

        $tiroir = null;

        foreach ($session->theoriqueParMode() as $ligne) {
            $mode = $ligne['mode'];
            $declare = $parMode->get($mode->id)['montant_constate'] ?? null;
            $constate = $declare === null ? null : round((float) $declare, 2);

            $session->rapprochements()->create([
                'mode_de_paiement_id' => $mode->id,
                'montant_theorique' => $ligne['theorique'],
                'montant_constate' => $constate,
                'ecart' => $constate === null ? null : round($constate - $ligne['theorique'], 2),
            ]);

            if ($mode->compte_en_caisse && $constate !== null) {
                $tiroir = round(($tiroir ?? 0.0) + $constate, 2);
            }
        }

        return $tiroir;
    }

    /**
     * Ce qui manque — ou ce qui est en trop — entre deux services.
     *
     * On attend de retrouver dans le tiroir ce que la session précédente y a
     * laissé, moins ce qui en est sorti depuis. Un passage de main à main entre
     * caissiers donne zéro ; un versement qui explique exactement la différence
     * aussi. Tout le reste est à justifier.
     *
     * Le montant n'est ni imposé ni contrôlé à la saisie : le caissier compte et
     * déclare, le système compare ensuite. Lui souffler le montant attendu
     * l'inviterait à le recopier sans ouvrir le tiroir, et la comparaison ne
     * vaudrait plus rien.
     *
     * Null quand il n'y a rien à comparer : première session de la caisse, ou
     * précédente fermée sans que le tiroir ait été compté.
     */
    private function ecartDeTransition(int $caisseId, float $fondsInitial): ?float
    {
        $precedente = SessionCaisse::query()
            ->where('caisse_id', $caisseId)
            ->where('statut', StatutSessionCaisse::Fermee->value)
            ->where('saisie_differee', false)
            ->orderByDesc('ferme_le')
            ->first();

        if ($precedente?->montant_reel === null) {
            return null;
        }

        $attendu = (float) $precedente->montant_reel - $precedente->montantVerseApresFermeture();

        return round($fondsInitial - $attendu, 2);
    }

    /**
     * Reprend les notes encore en service laissées par la session précédente.
     *
     * Une table qui mange encore à l'heure de la relève ne doit ni bloquer la
     * fermeture ni rester attachée à une caisse close : son règlement viendra
     * dans la session qui suit, et c'est là qu'il doit compter.
     *
     * Le report a lieu à l'OUVERTURE et non à la fermeture, faute de session
     * d'accueil à ce moment-là.
     *
     * Aucun argent ne change de tiroir au passage : une vente rapide réglée
     * d'avance peut attendre encore en cuisine, son paiement reste à la session
     * qui l'a reçu.
     */
    private function reporterNotesEnCours(int $caisseId, SessionCaisse $nouvelle): void
    {
        // Par la date et non par l'ordre de création : une saisie différée,
        // créée après coup, n'est la « précédente » de personne.
        $precedente = SessionCaisse::query()
            ->where('caisse_id', $caisseId)
            ->where('saisie_differee', false)
            ->whereKeyNot($nouvelle->id)
            ->orderByDesc('ouvert_le')
            ->orderByDesc('id')
            ->first();

        if ($precedente === null) {
            return;
        }

        $enCours = $precedente->commandes()
            ->whereIn('statut', [
                StatutCommandeClient::Ouverte->value,
                StatutCommandeClient::EnvoyeeEnCuisine->value,
            ])
            ->pluck('id')
            ->all();

        $this->fixerPaiements($enCours, $precedente->id);
        CommandeClient::query()->whereKey($enCours)->update(['session_caisse_id' => $nouvelle->id]);
    }

    /**
     * Attache à une session les paiements qu'elle a reçus, avant que leurs
     * notes ne la quittent : sans cela ils suivraient la note, et le même
     * argent serait compté dans deux tiroirs. Un paiement déjà fixé ne bouge
     * plus, même si la note est reportée plusieurs fois.
     *
     * @param  array<int, int>  $commandeIds
     */
    private function fixerPaiements(array $commandeIds, int $sessionId): void
    {
        Paiement::query()
            ->whereIn('commande_client_id', $commandeIds)
            ->whereNull('session_caisse_id')
            ->update(['session_caisse_id' => $sessionId]);
    }

    /**
     * Ferme une session ouverte : fige montant_theorique, montant_reel, ecart et
     * ferme_le. Seule une session ouverte peut être fermée (409 sinon).
     *
     * Les notes servies non réglées bloquent, sauf report explicite
     * (`reporter_impayes`, permission dédiée) : elles passent alors sur la
     * prochaine session ordinaire du point de vente, avec leur motif.
     *
     * Une saisie différée se ferme à la date choisie (`date_fin`), sans
     * comptage obligatoire, et seulement soldée : voir fermerDifferee().
     *
     * @param  array{rapprochements?: array<int, array{mode_de_paiement_id: int, montant_constate?: float|string|null}>, forcer?: bool, motif_forcage?: string|null, notes?: string|null, date_fin?: string|null, reporter_impayes?: bool, laisser_impayes?: bool, motif_report?: string|null, theorique_visible?: bool}  $data
     * @param  string|null  $userId  Signataire de la fermeture.
     *
     * @throws SessionCaisseException
     */
    public function fermer(SessionCaisse $session, array $data, ?string $userId = null): SessionCaisse
    {
        if (! $session->estOuverte()) {
            throw SessionCaisseException::dejaFermee($session->id);
        }

        if ($session->estSaisieDifferee()) {
            return $this->fermerDifferee($session, $data, $userId);
        }

        // Une note servie non réglée est un impayé : le client a consommé et
        // n'a pas payé. Fermer par-dessus la rendrait orpheline — son argent ne
        // compterait dans le théorique d'aucune caisse, et l'impayé
        // disparaîtrait sans trace. Les notes encore en cours de service, elles,
        // ne bloquent pas : voir ouvrir(), qui les reporte.
        $impayees = $session->notesServiesNonReglees();
        $reporter = (bool) ($data['reporter_impayes'] ?? false);

        // Réservé à l'import des journées passées : les impayés restent à leur
        // jour et se règlent plus tard. Jamais transmis par l'API.
        $laisser = (bool) ($data['laisser_impayes'] ?? false);

        if ($impayees->isNotEmpty() && ! $reporter && ! $laisser) {
            throw SessionCaisseException::notesNonReglees($session->id, $impayees->count());
        }

        // Le forçage passe outre le compte, jamais l'impayé : une note servie
        // non réglée reste bloquante, elle se solde ou s'annule.
        if (! ($data['forcer'] ?? false)) {
            $this->assertTousLesContenantsComptes($session, $data['rapprochements'] ?? []);
        }

        return DB::transaction(function () use ($session, $data, $userId, $impayees, $reporter): SessionCaisse {
            if ($reporter) {
                // Un acompte déjà reçu reste dans CE tiroir : seul le reste dû
                // passe à la session suivante.
                $this->fixerPaiements($impayees->modelKeys(), $session->id);

                foreach ($impayees as $note) {
                    ImpayeReporte::query()->create([
                        'commande_client_id' => $note->id,
                        'session_caisse_id' => $session->id,
                        'user_id' => $userId,
                        'montant' => $note->resteAPayer(),
                        'motif' => $data['motif_report'],
                    ]);
                }
            }

            $tiroir = $this->figerRapprochements($session, $data['rapprochements'] ?? []);

            $session->montant_theorique = (float) $session->fonds_initial + $session->montantEnCaisse();
            // Null et non zéro quand rien n'a été constaté dans le tiroir :
            // annoncer un manquant égal à la recette du service parce que
            // personne n'a compté serait pire que de ne rien annoncer.
            $session->montant_reel = $tiroir;
            $session->ecart = $tiroir === null ? null : $tiroir - $session->montant_theorique;
            $session->ferme_le = now();
            // Le geste de fermeture fige l'écart : le signer complète la piste
            // d'audit, `user_id` ne désignant que l'ouverture.
            $session->ferme_par = $userId;
            $session->fermeture_theorique_visible = (bool) ($data['theorique_visible'] ?? false);
            // Renseigné = la fermeture a été forcée. Les contenants non comptés
            // restent « non rapprochés », sans écart inventé.
            $session->motif_forcage = ($data['forcer'] ?? false) ? $data['motif_forcage'] : null;
            $session->statut = StatutSessionCaisse::Fermee;

            if (array_key_exists('notes', $data)) {
                $session->notes = $data['notes'];
            }

            $session->save();

            // La fiche d'établissement porte la tolérance d'écart : sans elle, le
            // `ecart_sens` renvoyé juste après la fermeture serait calculé avec
            // une tolérance de 0, et annoncerait « manquant » là où le site
            // tolère l'écart. Même chaîne que SessionCaisseController::RELATIONS.
            return $session->load([
                'caisse.pointDeVente.site.parametreEtablissement',
                'user',
                'fermePar',
                'rapprochements.modePaiement',
            ]);
        });
    }

    /**
     * Ferme une saisie différée à la date choisie.
     *
     * Elle doit être soldée : rien ne se reporte depuis le passé, le client a
     * payé depuis. Le comptage est facultatif — personne ne peut recompter le
     * tiroir d'hier ; un montant relevé sur la feuille de caisse peut être
     * saisi, sinon l'écart reste « non rapproché ».
     *
     * @param  array{rapprochements?: array<int, array{mode_de_paiement_id: int, montant_constate?: float|string|null}>, notes?: string|null, date_fin?: string|null, reporter_impayes?: bool}  $data
     *
     * @throws SessionCaisseException
     */
    private function fermerDifferee(SessionCaisse $session, array $data, ?string $userId): SessionCaisse
    {
        if ($data['reporter_impayes'] ?? false) {
            throw SessionCaisseException::reportImpossibleEnDifferee();
        }

        $restantes = $session->commandes()
            ->whereIn('statut', [
                StatutCommandeClient::Ouverte->value,
                StatutCommandeClient::EnvoyeeEnCuisine->value,
                StatutCommandeClient::Servie->value,
            ])
            ->count();

        if ($restantes > 0) {
            throw SessionCaisseException::differeeNonSoldee($session->id, $restantes);
        }

        $fin = Carbon::parse((string) $data['date_fin']);
        $this->assertSansChevauchement((int) $session->caisse_id, $session->ouvert_le, $fin, $session->id);

        return DB::transaction(function () use ($session, $data, $userId, $fin): SessionCaisse {
            $tiroir = $this->figerRapprochements($session, $data['rapprochements'] ?? []);

            $session->montant_theorique = (float) $session->fonds_initial + $session->montantEnCaisse();
            $session->montant_reel = $tiroir;
            $session->ecart = $tiroir === null ? null : $tiroir - $session->montant_theorique;
            $session->ferme_le = $fin;
            $session->ferme_par = $userId;
            $session->fermeture_theorique_visible = (bool) ($data['theorique_visible'] ?? false);
            $session->statut = StatutSessionCaisse::Fermee;

            if (array_key_exists('notes', $data)) {
                $session->notes = $data['notes'];
            }

            $session->save();

            return $session->load([
                'caisse.pointDeVente.site.parametreEtablissement',
                'user',
                'fermePar',
                'rapprochements.modePaiement',
            ]);
        });
    }

    /**
     * Refait les comptes d'une session fermée après la correction d'une vente
     * ou le règlement d'un impayé. Le compté ne bouge jamais, seul l'attendu et
     * l'écart suivent. Sans effet sur une session ouverte, calculée en direct.
     */
    public function recalculerFermeture(SessionCaisse $session): void
    {
        $session->refresh();

        if ($session->estOuverte()) {
            return;
        }

        $session->montant_theorique = (float) $session->fonds_initial + $session->montantEnCaisse();
        $session->ecart = $session->montant_reel === null
            ? null
            : round((float) $session->montant_reel - (float) $session->montant_theorique, 2);
        $session->save();

        $rapprochements = $session->rapprochements()->get()->keyBy('mode_de_paiement_id');

        foreach ($session->theoriqueParMode($rapprochements->keys()->all()) as $ligne) {
            $rapprochement = $rapprochements->get($ligne['mode']->id);

            if ($rapprochement === null) {
                // Mode créé après la fermeture : une ligne seulement s'il a servi.
                if ($ligne['theorique'] !== 0.0) {
                    $session->rapprochements()->create([
                        'mode_de_paiement_id' => $ligne['mode']->id,
                        'montant_theorique' => $ligne['theorique'],
                    ]);
                }

                continue;
            }

            $rapprochement->montant_theorique = $ligne['theorique'];
            $rapprochement->ecart = $rapprochement->montant_constate === null
                ? null
                : round((float) $rapprochement->montant_constate - $ligne['theorique'], 2);
            $rapprochement->save();
        }
    }

    /**
     * Supprime une session ouverte par erreur.
     *
     * Seulement si rien ne s'y est passé : aucun versement, aucun impayé
     * reporté ou repris, et aucune note portant quoi que ce soit (ligne,
     * paiement, remise). Les notes vides — une table ouverte puis oubliée —
     * partent avec elle et rendent leur table si elles l'occupaient. Tout le
     * reste est une trace qui se ferme, elle ne s'efface pas.
     *
     * @throws SessionCaisseException
     */
    public function supprimer(SessionCaisse $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = SessionCaisse::query()->lockForUpdate()->findOrFail($session->id);

            if (! $session->estOuverte()) {
                throw SessionCaisseException::suppressionImpossible($session->id, 'elle est déjà fermée');
            }

            if ($session->versements()->exists()) {
                throw SessionCaisseException::suppressionImpossible($session->id, 'de l\'argent est sorti de son tiroir');
            }

            $impayes = ImpayeReporte::query()
                ->where('session_caisse_id', $session->id)
                ->orWhere('session_reprise_id', $session->id)
                ->exists();

            if (Paiement::query()->where('session_caisse_id', $session->id)->exists()) {
                throw SessionCaisseException::suppressionImpossible($session->id, 'des impayés y ont été réglés');
            }

            if ($impayes) {
                throw SessionCaisseException::suppressionImpossible($session->id, 'elle a repris des impayés reportés');
            }

            $notes = $session->commandes()->with('table')->get();
            $garnies = $notes->filter(fn (CommandeClient $note): bool => $note->lignes()->exists()
                || $note->paiements()->exists()
                || $note->remises()->exists());

            if ($garnies->isNotEmpty()) {
                throw SessionCaisseException::suppressionImpossible(
                    $session->id,
                    'des notes portent des plats ou des paiements ('.$garnies->map(fn (CommandeClient $n): string => '#'.$n->id)->implode(', ').')'
                );
            }

            foreach ($notes as $note) {
                $table = $note->table;
                $note->delete();

                if (! $session->estSaisieDifferee() && $table !== null && $table->statut === StatutTable::Occupee) {
                    $table->statut = StatutTable::Libre;
                    $table->save();
                }
            }

            $session->delete();
        });
    }
}
