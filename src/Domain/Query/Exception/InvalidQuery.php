<?php

declare(strict_types=1);

/*
 * This file is part of the inuitcrm project.
 *
 * (c) Enzo Brigati <pro.enzobrg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Domain\Query\Exception;

use DomainException;

/**
 * Une requête de liste porte sur un champ que l'entité ne déclare pas.
 *
 * Vit auprès de la requête, seule à la lever : une définition d'entité n'a pas à connaître les
 * cas d'usage qui la consultent.
 *
 * Garde-fou de sécurité autant qu'erreur de contrat : un nom de champ finit concaténé dans le
 * SQL (un paramètre lié ne peut pas porter un nom de colonne) — refuser l'inconnu est ce qui
 * empêche une requête HTTP de dicter la clause `ORDER BY`.
 */
final class InvalidQuery extends DomainException
{
    public static function unknownFilterField(string $entity, string $field): self
    {
        return new self(\sprintf('Filtre sur un champ "%s" inconnu de l\'entité "%s".', $field, $entity));
    }

    public static function unknownSortField(string $entity, string $field): self
    {
        return new self(\sprintf('Tri sur un champ "%s" inconnu de l\'entité "%s".', $field, $entity));
    }

    public static function unknownProjectedField(string $entity, string $field): self
    {
        return new self(\sprintf('Projection sur un champ "%s" inconnu de l\'entité "%s".', $field, $entity));
    }
}
