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

namespace App\Infrastructure\Persistence\Acl;

use App\Domain\Metadata\EntityDefinition;

/**
 * Source d'accès **transitoire** : tout le monde voit tout.
 *
 * Elle existe pour que l'ouverture actuelle soit *déclarée* plutôt que subie. Sans elle,
 * `AccessFilter` sans contributeur rendrait `FALSE` et toute liste serait vide ; avec elle, le
 * régime ouvert est une ligne qu'on lit, qu'on cherche et qu'on supprime — au lieu d'un effet de
 * bord du fait que l'ACL n'est pas encore branchée.
 *
 * À retirer quand le `Role` ACL arrivera : elle deviendra la traduction du niveau `all`,
 * conditionnée au rôle de l'utilisateur, aux côtés des contributeurs `own` et `team`.
 */
final readonly class UnrestrictedAccess implements AccessConstraint
{
    /** Retour non nullable — covariance autorisée : cette source-là accorde toujours. */
    public function condition(EntityDefinition $definition, string $alias, string $parameterPrefix): AccessCondition
    {
        return new AccessCondition('TRUE');
    }
}
