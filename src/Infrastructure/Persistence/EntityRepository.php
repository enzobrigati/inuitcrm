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

namespace App\Infrastructure\Persistence;

use App\Application\Metadata\MetadataRegistry;
use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidRecord;
use App\Domain\Metadata\Exception\UnknownEntity;
use App\Domain\Record;
use App\Infrastructure\Persistence\Schema\SchemaFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Types\Exception\TypesException;
use Doctrine\DBAL\Types\Type;
use Psr\Clock\ClockInterface;
use UnexpectedValueException;

/**
 * Lit et écrit des enregistrements d'entités dynamiques via DBAL, piloté par les métadonnées —
 * sans classe d'entité écrite à la main (c'est la couche qui juge l'ADR n°1).
 *
 * La conversion des valeurs réutilise la `Table` cible de `SchemaFactory` : on relit avec les
 * types exacts qui ont servi à écrire. Point unique de vérité, aucun mapping parallèle.
 */
final class EntityRepository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly MetadataRegistry $registry,
        private readonly SchemaFactory $schemaFactory,
        private readonly TableNaming $tableNaming,
        private readonly ClockInterface $clock,
    ) {
    }

    public function find(string $entity, int $id): ?Record
    {
        $definition = $this->definition($entity);

        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT * FROM %s WHERE id = ?', $this->tableNaming->tableName($definition)),
            [$id],
        );

        if (false === $row) {
            return null;
        }

        return $this->hydrate($definition, $row);
    }

    /**
     * Insère un enregistrement neuf et le rend rechargé (id généré + valeurs), identique à un
     * `find` — grâce à `RETURNING *` réhydraté par le chemin de lecture.
     *
     * @throws Exception
     * @throws TypesException
     */
    public function insert(string $entity, Record $record): Record
    {
        if (null !== $record->id) {
            throw InvalidRecord::alreadyPersisted();
        }

        $definition = $this->definition($entity);
        $this->validate($definition, $record);

        $table = $this->schemaFactory->table($definition);
        $now = $this->clock->now();

        // Colonnes écrites : timestamps système + valeurs métier (déjà validées → clés connues,
        // requis présents). Jamais `id` (identity) ; owner/team omis → NULL (ACL à venir).
        $write = ['created_at' => $now, 'updated_at' => $now, ...$record->values()];

        $columns = [];
        $placeholders = [];
        $params = [];
        $types = [];
        foreach ($write as $column => $value) {
            $columns[] = $column;
            $placeholders[] = '?';
            $params[] = $value;
            // Conversion PHP → base par le même Type que la lecture : symétrie exacte.
            $types[] = Type::lookupName($table->getColumn($column)->getType());
        }

        $row = $this->connection->fetchAssociative(
            \sprintf(
                'INSERT INTO %s (%s) VALUES (%s) RETURNING *',
                $this->tableNaming->tableName($definition),
                implode(', ', $columns),
                implode(', ', $placeholders),
            ),
            $params,
            $types,
        );

        if (false === $row) {
            throw new UnexpectedValueException('INSERT ... RETURNING * n\'a renvoyé aucune ligne.');
        }

        return $this->hydrate($definition, $row);
    }

    /**
     * Met à jour un enregistrement persisté : n'écrit que les colonnes modifiées (dirty-tracking)
     * plus `updated_at`, et rend l'enregistrement rechargé via `RETURNING *`.
     *
     * @throws InvalidRecord  si l'enregistrement n'a pas d'identité, ou si un changement viole le contrat
     * @throws Exception
     * @throws TypesException
     */
    public function update(string $entity, Record $record): Record
    {
        if (null === $record->id) {
            throw InvalidRecord::notPersisted();
        }

        $definition = $this->definition($entity);

        $changes = $record->changes();
        if ([] === $changes) {
            return $record; // rien de modifié → aucune écriture
        }

        $this->validateChanges($definition, $changes);

        $table = $this->schemaFactory->table($definition);

        // N'écrit que les champs modifiés + updated_at ; created_at ne bouge pas.
        $write = [...$changes, 'updated_at' => $this->clock->now()];

        $assignments = [];
        $params = [];
        $types = [];
        foreach ($write as $column => $value) {
            $assignments[] = \sprintf('%s = ?', $column);
            $params[] = $value;
            $types[] = Type::lookupName($table->getColumn($column)->getType());
        }
        $params[] = $record->id;
        $types[] = Type::lookupName($table->getColumn('id')->getType());

        $row = $this->connection->fetchAssociative(
            \sprintf(
                'UPDATE %s SET %s WHERE id = ? RETURNING *',
                $this->tableNaming->tableName($definition),
                implode(', ', $assignments),
            ),
            $params,
            $types,
        );

        if (false === $row) {
            throw new UnexpectedValueException(\sprintf('Enregistrement #%d introuvable pour mise à jour.', $record->id));
        }

        return $this->hydrate($definition, $row);
    }

    private function definition(string $entity): EntityDefinition
    {
        return $this->registry->entity($entity) ?? throw UnknownEntity::named($entity);
    }

    /**
     * Vérifie que le sac de valeurs respecte le contrat de l'entité : aucune clé inconnue (typo ou
     * colonne système faufilée), et chaque champ `NOT NULL` présent et non nul.
     *
     * @throws InvalidRecord
     */
    private function validate(EntityDefinition $definition, Record $record): void
    {
        foreach (array_keys($record->values()) as $key) {
            if (null === $definition->field($key)) {
                throw InvalidRecord::unknownField($definition->name, $key);
            }
        }

        foreach ($definition->fields() as $field) {
            if ($field->nullable) {
                continue;
            }

            if (!$record->has($field->name) || null === $record->get($field->name)) {
                throw InvalidRecord::missingRequiredField($definition->name, $field->name);
            }
        }
    }

    /**
     * Valide les champs modifiés d'un update : chaque clé est un champ métier connu, et aucun champ
     * `NOT NULL` n'est ramené à null.
     *
     * @param array<string, mixed> $changes
     *
     * @throws InvalidRecord
     */
    private function validateChanges(EntityDefinition $definition, array $changes): void
    {
        foreach ($changes as $field => $value) {
            $definitionField = $definition->field($field);
            if (null === $definitionField) {
                throw InvalidRecord::unknownField($definition->name, $field);
            }

            if (!$definitionField->nullable && null === $value) {
                throw InvalidRecord::missingRequiredField($definition->name, $field);
            }
        }
    }

    /**
     * Transforme une ligne brute (valeurs pilote) en Record typé : chaque colonne est convertie
     * par son `Type` DBAL, tel que défini dans la table cible. L'`id` devient l'identité ; le reste
     * (système + métier) peuple le sac de valeurs.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(EntityDefinition $definition, array $row): Record
    {
        $table = $this->schemaFactory->table($definition);
        $platform = $this->connection->getDatabasePlatform();

        $values = [];
        foreach ($row as $column => $rawValue) {
            $values[$column] = $table->getColumn($column)->getType()->convertToPHPValue($rawValue, $platform);
        }

        $id = $values['id'];
        if (!\is_int($id)) {
            // La colonne `id` est un BIGINT converti par DBAL : entier tant qu'il tient dans un int PHP.
            throw new UnexpectedValueException(\sprintf('Identité attendue entière, obtenu %s.', get_debug_type($id)));
        }

        unset($values['id']);

        return Record::persisted($id, $values);
    }
}
