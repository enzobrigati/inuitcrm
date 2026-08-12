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

namespace App\Domain;

/**
 * Une tranche de résultats et le nombre total d'enregistrements qui satisfont la requête,
 * **hors** limite et décalage — sans lui, aucun « page 2 sur 7 » n'est calculable.
 *
 * Le total est soumis aux mêmes conditions et au même filtre d'accès que la tranche : compter
 * ce qu'on n'a pas le droit de voir divulguerait son existence.
 */
final readonly class RecordPage
{
    /**
     * @param list<Record> $records
     */
    public function __construct(
        public array $records,
        public int $total,
    ) {
    }
}
