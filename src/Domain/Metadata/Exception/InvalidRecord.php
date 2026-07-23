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
 * Un enregistrement viole le contrat de son entité au moment de l'écriture.
 *
 * Erreur de contrat côté repository (le champ vient du code) : la validation *utilisateur*
 * (formulaire) est une couche au-dessus, distincte. Named constructors → messages centralisés.
 */
final class InvalidRecord extends DomainException
{
    public static function unknownField(string $entity, string $field): self
    {
        return new self(\sprintf('Champ "%s" inconnu sur l\'entité "%s".', $field, $entity));
    }

    public static function missingRequiredField(string $entity, string $field): self
    {
        return new self(\sprintf('Champ requis "%s" manquant (ou nul) pour l\'entité "%s".', $field, $entity));
    }

    public static function alreadyPersisted(): self
    {
        return new self('Insertion impossible : l\'enregistrement porte déjà une identité (utiliser update).');
    }

    public static function notPersisted(): self
    {
        return new self('Mise à jour impossible : l\'enregistrement n\'a pas d\'identité (utiliser insert).');
    }
}
