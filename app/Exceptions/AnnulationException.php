<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Exception métier du module annulation.
 *
 * Porte un code HTTP exploité par le handler global (bootstrap/app.php).
 */
class AnnulationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function ligneNonAnnulable(int $commandeId): self
    {
        return new self("Les lignes de la commande (id: {$commandeId}) ne sont plus annulables (commande encaissée ou annulée).", 409);
    }

    public static function commandeNonAnnulable(int $commandeId): self
    {
        return new self("La commande (id: {$commandeId}) n'est annulable que tant qu'elle est ouverte ou envoyée en cuisine.", 409);
    }

    public static function payeeDansUneCaisseFermee(int $commandeId): self
    {
        return new self("La commande (id: {$commandeId}) a été payée dans une caisse déjà fermée. Marquez-la servie, puis utilisez « Annuler la vente ».", 409);
    }

    public static function platDeMenuAuBrouillon(int $ligneId): self
    {
        return new self("Le plat (ligne {$ligneId}) fait partie d'un menu qui n'est pas encore parti en cuisine : retirez le menu entier pour changer ses choix.");
    }
}
