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
use DateTimeImmutable;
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
final readonly class EntityRepository
{
    public function __construct(
        private Connection $connection,
        private MetadataRegistry $registry,
        private SchemaFactory $schemaFactory,
        private TableNaming $tableNaming,
        private ClockInterface $clock,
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
        $definition->validate($record);

        $table = $this->schemaFactory->table($definition);
        $now = $this->clock->now();

        // Colonnes écrites : attributs système + valeurs métier (déjà validées → clés connues,
        // requis présents). Jamais `id` (identity). `created_by_id` reste NULL faute d'acteur
        // courant : à brancher avec l'authentification. `owner_id` vient de l'enregistrement —
        // vide, il le rendra *invisible* dès que le filtre ACL existera (ADR n°16).
        $write = [
            'created_at' => $now,
            'updated_at' => $now,
            'owner_id' => $record->ownerId(),
            ...$record->values(),
        ];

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
        $ownerChanged = $record->ownerChanged();

        if ([] === $changes && !$ownerChanged) {
            return $record; // rien de modifié → aucune écriture
        }

        $definition->validateChanges($changes);

        $table = $this->schemaFactory->table($definition);

        // N'écrit que les champs modifiés + updated_at ; created_at ne bouge pas. Une
        // réassignation seule (sans changement métier) suffit à déclencher l'écriture.
        $write = [...$changes, 'updated_at' => $this->clock->now()];

        if ($ownerChanged) {
            $write['owner_id'] = $record->ownerId();
        }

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
     * Transforme une ligne brute en `Record` typé : chaque colonne est convertie par le `Type`
     * DBAL de la table cible. Le tri métier/système se fait **par les métadonnées** — est métier
     * ce que la définition déclare, système tout le reste (ADR n°19).
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(EntityDefinition $definition, array $row): Record
    {
        $table = $this->schemaFactory->table($definition);
        $platform = $this->connection->getDatabasePlatform();

        $converted = [];
        foreach ($row as $column => $rawValue) {
            $converted[$column] = $table->getColumn($column)->getType()->convertToPHPValue($rawValue, $platform);
        }

        return Record::persisted(
            id: self::requireInt($converted, 'id'),
            values: array_intersect_key($converted, $definition->fields()),
            createdAt: self::nullableDateTime($converted, 'created_at'),
            updatedAt: self::nullableDateTime($converted, 'updated_at'),
            ownerId: self::nullableInt($converted, 'owner_id'),
            createdById: self::nullableInt($converted, 'created_by_id'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function requireInt(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!\is_int($value)) {
            // BIGINT converti par DBAL : entier tant qu'il tient dans un int PHP.
            throw new UnexpectedValueException(\sprintf('Colonne "%s" attendue entière, obtenu %s.', $column, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function nullableInt(array $row, string $column): ?int
    {
        $value = $row[$column] ?? null;

        return null === $value ? null : self::requireInt($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function nullableDateTime(array $row, string $column): ?DateTimeImmutable
    {
        $value = $row[$column] ?? null;

        if (null !== $value && !$value instanceof DateTimeImmutable) {
            throw new UnexpectedValueException(\sprintf('Colonne "%s" attendue horodatée, obtenu %s.', $column, get_debug_type($value)));
        }

        return $value;
    }
}
