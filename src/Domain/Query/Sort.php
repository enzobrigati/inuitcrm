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

/** Un critère de tri sur un champ métier. */
final readonly class Sort
{
    public function __construct(
        public string $field,
        public Direction $direction = Direction::Asc,
    ) {
    }
}
