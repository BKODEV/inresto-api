<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Exception métier de la correction des ventes passées.
 *
 * Porte un code HTTP exploité par le handler global (bootstrap/app.php).
 */
class CorrectionVenteException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function noteNonCorrigeable(int $commandeId): self
    {
        return new self("La note #{$commandeId} n'est ni servie ni encaissée : il n'y a pas de vente à corriger.", 409);
    }

    public static function ligneInconnue(int $ligneId): self
    {
        return new self("La ligne #{$ligneId} n'est pas une ligne active de cette note : rechargez la note.", 409);
    }

    public static function paiementInconnu(int $paiementId): self
    {
        return new self("Le paiement #{$paiementId} n'appartient pas à cette note : rechargez la note.", 409);
    }

    public static function menuNonAjoutable(): self
    {
        return new self('Un menu ne peut pas être ajouté par correction : ses plats sont à choisir.');
    }

    public static function trop(float $du, float $regle): self
    {
        return new self(sprintf('Les paiements (%s) dépassent le montant dû (%s).', number_format($regle, 0, ',', ' '), number_format($du, 0, ',', ' ')));
    }

    public static function rienAChanger(): self
    {
        return new self('Aucun changement à enregistrer.');
    }

    public static function pasUnImpaye(int $commandeId): self
    {
        return new self("La note #{$commandeId} n'est pas un impayé d'une session fermée.", 409);
    }

    public static function sessionIntrouvable(): self
    {
        return new self('Aucune session ouverte sur ce point de vente pour recevoir ce règlement, ou plusieurs : précisez la session.', 409);
    }

    public static function sessionInvalide(): self
    {
        return new self('Cette session ne peut pas recevoir ce règlement : autre point de vente, ou antérieure à la vente.');
    }

    public static function montantSuperieurAuReste(float $reste): self
    {
        return new self(sprintf('Le montant dépasse le reste à payer (%s).', number_format($reste, 0, ',', ' ')));
    }
}
