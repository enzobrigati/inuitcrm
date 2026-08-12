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
 * Sens d'un tri. Adossé à une chaîne pour transiter dans une URL de liste (`?sort=date&dir=desc`)
 * sans conversion maison — `tryFrom()` refusera tout le reste.
 */
enum Direction: string
{
    case Asc = 'asc';
    case Desc = 'desc';
}
