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
use App\Domain\Metadata\Exception\InvalidRecord;
use App\Domain\Record;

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

    /**
     * Vérifie qu'un enregistrement **complet** respecte le contrat : aucune clé inconnue (typo,
     * ou colonne système faufilée dans les valeurs métier), et chaque champ `NOT NULL` présent
     * et non nul.
     *
     * Règle de domaine, donc portée par la définition et non par le repository : c'est elle qui
     * sait ce qu'est un champ requis, et l'infrastructure n'a pas à lever d'exception métier.
     *
     * @throws InvalidRecord
     */
    public function validate(Record $record): void
    {
        foreach (array_keys($record->values()) as $key) {
            if (null === $this->field($key)) {
                throw InvalidRecord::unknownField($this->name, $key);
            }
        }

        foreach ($this->fields as $field) {
            if ($field->nullable) {
                continue;
            }

            if (!$record->has($field->name) || null === $record->get($field->name)) {
                throw InvalidRecord::missingRequiredField($this->name, $field->name);
            }
        }
    }

    /**
     * Vérifie un jeu de modifications **partiel** : chaque clé est un champ connu, et aucun champ
     * `NOT NULL` n'est ramené à null. À la différence de {@see validate()}, n'exige pas la
     * présence des requis — un update ne touche que ce qu'il déclare.
     *
     * @param array<string, mixed> $changes
     *
     * @throws InvalidRecord
     */
    public function validateChanges(array $changes): void
    {
        foreach ($changes as $name => $value) {
            $field = $this->field($name);
            if (null === $field) {
                throw InvalidRecord::unknownField($this->name, $name);
            }

            if (!$field->nullable && null === $value) {
                throw InvalidRecord::missingRequiredField($this->name, $name);
            }
        }
    }
}
