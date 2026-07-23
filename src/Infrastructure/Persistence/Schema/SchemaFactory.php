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

namespace App\Infrastructure\Persistence\Schema;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidDefinition;
use App\Domain\Metadata\FieldType;
use App\Infrastructure\Persistence\TableNaming;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Construit le schéma DBAL cible à partir des métadonnées.
 *
 * Ici vivent les deux décisions du moteur : le mapping type métier → colonne SQL,
 * et l'injection des champs système présents sur toute entité (dont ceux de l'ACL).
 * Ne dépend que du Domain et de DBAL → testable sans conteneur.
 */
final class SchemaFactory
{
    /** Noms réservés au moteur : un champ métier ne peut pas les réutiliser. */
    private const array SYSTEM_COLUMNS = ['id', 'created_at', 'updated_at', 'owner_id', 'team_id'];

    public function __construct(
        private readonly TableNaming $tableNaming,
    ) {
    }

    /**
     * @param iterable<EntityDefinition> $definitions
     *
     * @throws InvalidDefinition si un champ métier réutilise un nom système réservé
     */
    public function createSchema(iterable $definitions): Schema
    {
        $tables = [];

        foreach ($definitions as $definition) {
            $tables[] = $this->table($definition);
        }

        return new Schema($tables);
    }

    /**
     * Table cible d'une entité : les mêmes définitions de colonnes (système + métier) que celles
     * matérialisées au rebuild. Exposée pour que le repository *relise* les valeurs avec les types
     * exacts qui ont servi à les écrire — une seule source de vérité, pas de mapping dupliqué.
     *
     * @throws InvalidDefinition si un champ métier réutilise un nom système réservé
     */
    public function table(EntityDefinition $definition): Table
    {
        $table = new Table($this->tableNaming->tableName($definition));

        $this->addSystemColumns($table);

        foreach ($definition->fields() as $field) {
            if (\in_array($field->name, self::SYSTEM_COLUMNS, true)) {
                throw InvalidDefinition::reservedFieldName($definition->name, $field->name);
            }

            $table->addColumn(
                $field->name,
                $this->columnType($field->type),
                ['notnull' => !$field->nullable],
            );
        }

        return $table;
    }

    /**
     * Colonnes présentes sur chaque entité : identité, horodatage, et propriété (owner/team)
     * sur laquelle l'ACL filtrera. Pas de FK vers users/teams : ce modèle n'existe pas encore.
     */
    private function addSystemColumns(Table $table): void
    {
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $table->addColumn('created_at', Types::DATETIMETZ_IMMUTABLE);
        $table->addColumn('updated_at', Types::DATETIMETZ_IMMUTABLE);
        $table->addColumn('owner_id', Types::BIGINT, ['notnull' => false]);
        $table->addColumn('team_id', Types::BIGINT, ['notnull' => false]);

        $table->addPrimaryKeyConstraint(
            PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create(),
        );
        $table->addIndex(['owner_id']);
        $table->addIndex(['team_id']);
    }

    private function columnType(FieldType $type): string
    {
        return match ($type) {
            FieldType::String => Types::STRING,
            FieldType::Integer => Types::INTEGER,
            FieldType::Boolean => Types::BOOLEAN,
            FieldType::Date => Types::DATE_IMMUTABLE,
            FieldType::Money => Types::BIGINT,
        };
    }
}
