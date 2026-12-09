<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Exception métier du changement d'unité de stockage d'une matière.
 *
 * Porte un code HTTP exploité par le handler global (bootstrap/app.php).
 */
class ChangementUniteException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function memeUnite(): self
    {
        return new self('La matière est déjà suivie dans cette unité.');
    }

    /**
     * @param  list<string>  $lignes
     */
    public static function quantitesPerdues(array $lignes): self
    {
        return new self('Ce facteur ramènerait à zéro des quantités (3 décimales) : '.implode(' ; ', $lignes).'.');
    }
}
