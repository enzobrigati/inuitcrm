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
 * Description d'une entité métier : un nom logique et ses champs.
 *
 * Ne contient que les champs *métier*. Les champs système (id, dates, propriétaire, équipe)
 * seront ajoutés par le moteur au rebuild — pas déclarés ici.
 */
final readonly class EntityDefinition
{
    private const string NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /** @var array<string, FieldDefinition> indexé par nom de champ */
    private array $fields;

    /**
     * @param list<FieldDefinition> $fields
     *
     * @throws InvalidDefinition si le nom est invalide ou un champ est déclaré en double
     */
    public function __construct(
        public string $name,
        array $fields,
    ) {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw InvalidDefinition::invalidEntityName($name);
        }

        $indexed = [];
        foreach ($fields as $field) {
            if (isset($indexed[$field->name])) {
                throw InvalidDefinition::duplicateField($name, $field->name);
            }

            $indexed[$field->name] = $field;
        }

        $this->fields = $indexed;
    }

    /** @return array<string, FieldDefinition> */
    public function fields(): array
    {
        return $this->fields;
    }

    public function field(string $name): ?FieldDefinition
    {
        return $this->fields[$name] ?? null;
    }
}
