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

namespace App\Domain\Metadata\Exception;

use DomainException;

/**
 * Une définition de métadonnées viole une règle du domaine.
 *
 * `DomainException` (donc `LogicException`) : en source module, c'est une erreur de
 * déclaration à corriger dans le code. Named constructors → messages centralisés.
 */
final class InvalidDefinition extends DomainException
{
    public static function invalidEntityName(string $name): self
    {
        return new self(\sprintf('Nom d\'entité invalide : "%s" (attendu : minuscule, chiffres, "_", initiale alphabétique).', $name));
    }

    public static function invalidFieldName(string $name): self
    {
        return new self(\sprintf('Nom de champ invalide : "%s" (attendu : minuscule, chiffres, "_", initiale alphabétique).', $name));
    }

    public static function duplicateField(string $entity, string $field): self
    {
        return new self(\sprintf('Champ "%s" déclaré en double sur l\'entité "%s".', $field, $entity));
    }

    public static function reservedFieldName(string $entity, string $field): self
    {
        return new self(\sprintf('Champ "%s" de l\'entité "%s" : nom réservé au moteur (champ système).', $field, $entity));
    }
}
