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
 * Assemble les sources d'accès en une seule condition, jointes par `OR` — la disjonction
 * extensible de l'ADR n°14.
 *
 * Le résultat s'injecte **dans** la requête, jamais après : filtrer en PHP ce que la base a déjà
 * renvoyé fausserait le total et la pagination, et transporterait des données non autorisées.
 */
final readonly class AccessFilter
{
    /**
     * @param iterable<AccessConstraint> $constraints
     */
    public function __construct(
        private iterable $constraints,
    ) {
    }

    /**
     * Condition d'accès pour cette entité.
     *
     * Aucune source ne s'applique → `FALSE`, donc aucune ligne. C'est délibéré et c'est la règle
     * de l'ADR n°16 : dans le doute, refuser. Une disjonction vide traduite en « tout voir » ferait
     * de chaque contributeur mal enregistré une fuite silencieuse, alors qu'une liste vide se
     * signale d'elle-même. L'accès non restreint doit donc être **déclaré** par un contributeur
     * (cf. {@see UnrestrictedAccess}), jamais obtenu par omission.
     */
    public function condition(EntityDefinition $definition, string $alias): AccessCondition
    {
        $sql = [];
        $parameters = [];
        $types = [];

        $index = 0;
        foreach ($this->constraints as $constraint) {
            // Préfixe unique par contributeur : deux sources peuvent nommer leur paramètre « me »
            // sans se connaître, et la dernière liée écraserait l'autre.
            $condition = $constraint->condition($definition, $alias, \sprintf('acl%d_', $index++));

            if (null === $condition) {
                continue;
            }

            $sql[] = \sprintf('(%s)', $condition->sql);
            $parameters = [...$parameters, ...$condition->parameters];
            $types = [...$types, ...$condition->types];
        }

        if ([] === $sql) {
            return new AccessCondition('FALSE');
        }

        return new AccessCondition(implode(' OR ', $sql), $parameters, $types);
    }
}
