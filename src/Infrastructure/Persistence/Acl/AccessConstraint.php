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
 * Une **source d'accès** : une raison, et une seule, pour laquelle l'utilisateur courant a le
 * droit de voir un enregistrement (« j'en suis responsable », « mon équipe le partage », plus
 * tard « un champ déclaré `grantsAccess` me désigne »).
 *
 * Les implémentations sont collectées et assemblées en `OR` par {@see AccessFilter}. C'est la
 * forme imposée par l'ADR n°14 : ajouter un vecteur d'accès doit être l'ajout d'un contributeur,
 * jamais la réécriture du filtre — seule partie du système qui ne se rétro-fitte pas.
 */
interface AccessConstraint
{
    /**
     * Condition accordant l'accès, ou `null` si cette source n'accorde rien ici (entité hors de
     * son champ, utilisateur sans équipe…) — auquel cas elle disparaît simplement de la
     * disjonction, sans l'élargir ni la restreindre.
     *
     * @param string $alias           alias de la table interrogée, à qualifier les colonnes
     * @param string $parameterPrefix préfixe réservé à ce contributeur ; tout paramètre nommé doit
     *                                le porter, sinon deux sources se marcheraient dessus
     */
    public function condition(EntityDefinition $definition, string $alias, string $parameterPrefix): ?AccessCondition;
}
