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

namespace App\Domain\Metadata;

/**
 * Types de champ que le moteur sait matérialiser (colonne SQL) puis convertir (valeur PHP).
 *
 * Liste fermée : un champ ne peut pas déclarer un type qu'on ne saurait ni stocker ni relire.
 * Le type `relation` viendra en Phase 2 avec un vrai besoin (Visite guidée → Guide).
 */
enum FieldType: string
{
    case String = 'string';
    case Integer = 'integer';
    case Boolean = 'boolean';
    case Date = 'date';
    case Money = 'money';
}
