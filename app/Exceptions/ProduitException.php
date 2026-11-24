<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Exception métier du module produit.
 *
 * Porte un code HTTP exploité par le handler global (bootstrap/app.php).
 */
class ProduitException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function suppressionAvecFicheActive(int $produitId): self
    {
        return new self("Impossible de supprimer le produit (id: {$produitId}) : il est référencé dans une fiche technique active.", 409);
    }

    public static function suppressionProposeDansUnMenu(int $produitId): self
    {
        return new self("Impossible de supprimer le produit (id: {$produitId}) : il est proposé dans au moins un menu.", 409);
    }

    public static function pasUnMenu(int $produitId): self
    {
        return new self("Le produit (id: {$produitId}) n'est pas un menu : il n'a pas de composition.", 422);
    }

    public static function menuDansUnMenu(string $libelle): self
    {
        return new self("« {$libelle} » est un menu : un menu ne peut pas en contenir un autre.", 422);
    }

    public static function sectionEtrangere(int $sectionId): self
    {
        return new self("La section (id: {$sectionId}) n'appartient pas à ce menu.", 422);
    }

    public static function menuAvecFicheActive(int $produitId): self
    {
        return new self("Le produit (id: {$produitId}) a une fiche technique active : un menu se compose de plats, il n'a pas de fiche à lui.", 409);
    }

    public static function menuAvecComposition(int $produitId): self
    {
        return new self("Le produit (id: {$produitId}) a une composition de menu : retirez ses sections avant d'en faire un produit simple.", 409);
    }

    public static function devenirMenuEnEtantPropose(int $produitId): self
    {
        return new self("Le produit (id: {$produitId}) est proposé dans un menu : il ne peut pas devenir lui-même un menu.", 409);
    }
}
