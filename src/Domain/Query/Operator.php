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

namespace App\Domain\Query;

/**
 * Comparaison d'un filtre. Quatre cas seulement : l'égalité et son contraire, plus les deux
 * bornes d'une plage — de quoi servir « les visites en français à partir de telle date »,
 * c'est-à-dire le besoin réel. Un opérateur de plus, c'est un `case` ici et une branche dans
 * la traduction SQL du repository ; rien à gagner à les deviner d'avance.
 *
 * La traduction en SQL n'est **pas** ici : le `Domain` ne connaît aucune base de données.
 */
enum Operator: string
{
    case Equals = 'eq';
    case NotEquals = 'neq';
    case GreaterThanOrEqual = 'gte';
    case LessThanOrEqual = 'lte';

    /**
     * L'absence de valeur ne se compare qu'à l'identité. Une borne de plage face à `null` n'a
     * pas de sens et ne produirait aucune ligne, silencieusement.
     */
    public function acceptsNull(): bool
    {
        return match ($this) {
            self::Equals, self::NotEquals => true,
            self::GreaterThanOrEqual, self::LessThanOrEqual => false,
        };
    }
}
