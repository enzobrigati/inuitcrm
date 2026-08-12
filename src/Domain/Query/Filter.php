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

use InvalidArgumentException;

/**
 * Une condition sur un champ métier. Le nom du champ n'est vérifié qu'au moment où la requête
 * rencontre sa définition ({@see RecordQuery::validateAgainst()}) : un filtre seul ne sait pas
 * de quelle entité il parle.
 */
final readonly class Filter
{
    public function __construct(
        public string $field,
        public Operator $operator,
        public mixed $value = null,
    ) {
        if (null === $value && !$operator->acceptsNull()) {
            throw new InvalidArgumentException(\sprintf('L\'opérateur "%s" n\'accepte pas une valeur nulle (champ "%s").', $operator->value, $field));
        }
    }
}
