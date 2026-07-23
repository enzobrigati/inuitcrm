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

use App\Domain\Metadata\Exception\InvalidDefinition;

/**
 * Description d'un champ métier : son nom technique, son type, et s'il accepte l'absence de valeur.
 *
 * `$nullable` pilotera le NOT NULL de la colonne au rebuild.
 * Immuable : une définition se lit, elle ne se mute pas.
 */
final readonly class FieldDefinition
{
    private const string NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * @throws InvalidDefinition si le nom n'est pas un identifiant valide
     */
    public function __construct(
        public string $name,
        public FieldType $type,
        public bool $nullable = false,
    ) {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw InvalidDefinition::invalidFieldName($name);
        }
    }
}
