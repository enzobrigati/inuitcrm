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
 *
 * Porte aussi la **dérivation** de ses clés de traduction : aucun libellé n'est stocké dans les
 * métadonnées, seule la convention de nommage l'est (ADR n°24). Un libellé saisi deviendrait sa
 * propre clé — le renommer orphelinerait les autres locales.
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

    /** Clé du libellé singulier de l'entité — « Visite guidée ». */
    public function labelKey(): string
    {
        return $this->name.'.label';
    }

    /**
     * Clé du libellé pluriel — « Visites guidées ». Champ distinct et non dérivé : aucune règle
     * de pluralisation fiable en français (`travail`/`travaux`).
     */
    public function labelPluralKey(): string
    {
        return $this->name.'.label_plural';
    }

    /**
     * Clé du libellé d'un champ. Préfixe et non clé complète : `.help`, `.placeholder` et les
     * libellés d'options viendront s'y suffixer sans ajouter d'attribut aux métadonnées.
     */
    public function fieldLabelKey(string $field): string
    {
        return $this->name.'.field.'.$field.'.label';
    }
}
