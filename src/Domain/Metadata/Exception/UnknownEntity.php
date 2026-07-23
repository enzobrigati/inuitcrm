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
 * On a demandé une entité qu'aucun module ne déclare.
 *
 * `DomainException` : le nom d'entité vient du code (contrôleur, commande) → une demande pour
 * un nom inexistant est une erreur de programmation, pas une entrée à valider.
 */
final class UnknownEntity extends DomainException
{
    public static function named(string $name): self
    {
        return new self(\sprintf('Entité inconnue : "%s" (aucun module ne la déclare).', $name));
    }
}
