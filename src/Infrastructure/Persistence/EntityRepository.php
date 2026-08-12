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
use App\Domain\Query\Direction;
use App\Domain\Query\Exception\InvalidQuery;
use App\Domain\Query\Operator;
use App\Domain\Query\RecordQuery;
use App\Domain\Record;
use App\Domain\RecordPage;
use App\Infrastructure\Persistence\Acl\AccessFilter;
use App\Infrastructure\Persistence\Schema\SchemaFactory;
use App\Infrastructure\Security\CurrentActor;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\Table;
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
    /** Alias de la table interrogée : les sources d'accès en ont besoin pour qualifier leurs colonnes. */
    private const string ALIAS = 'r';

    public function __construct(
        private Connection $connection,
        private MetadataRegistry $registry,
        private SchemaFactory $schemaFactory,
        private TableNaming $tableNaming,
        private ClockInterface $clock,
        private CurrentActor $actor,
        private AccessFilter $accessFilter,
    ) {
    }

    /**
     * Liste les enregistrements satisfaisant la requête, filtrés par l'ACL, avec le total hors
     * pagination.
     *
     * Le filtre d'accès entre **dans** la requête (ADR n°4) : un post-filtrage en PHP fausserait
     * le total, décalerait la pagination et ferait transiter des lignes non autorisées.
     *
     * @throws InvalidQuery   si un champ cité n'est pas déclaré par l'entité
     * @throws Exception
     * @throws TypesException
     */
    public function list(string $entity, RecordQuery $query = new RecordQuery()): RecordPage
    {
        $definition = $this->definition($entity);
        $query->validateAgainst($definition);

        $table = $this->schemaFactory->table($definition);
        $from = \sprintf('%s %s', $this->tableNaming->tableName($definition), self::ALIAS);

        [$where, $params, $types] = $this->conditions($definition, $table, $query);

        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT %s FROM %s WHERE %s %s',
                $this->selection($table, $definition, $query),
                $from,
                $where,
                $this->ordering($query),
            ),
            $params,
            $types,
        );

        // Total soumis aux mêmes conditions : compter ce qu'on ne peut pas voir le divulguerait.
        $total = $this->connection->fetchOne(
            \sprintf('SELECT COUNT(*) FROM %s WHERE %s', $from, $where),
            $params,
            $types,
        );

        if (!is_numeric($total)) {
            throw new UnexpectedValueException(\sprintf('COUNT(*) attendu numérique, obtenu %s.', get_debug_type($total)));
        }

        return new RecordPage(
            array_map(fn (array $row): Record => $this->hydrate($definition, $row), $rows),
            (int) $total,
        );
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
        $record->validateAgainst($definition);

        $table = $this->schemaFactory->table($definition);
        $now = $this->clock->now();

        // Colonnes écrites : attributs système + valeurs métier (déjà validées → clés connues,
        // requis présents). Jamais `id` (identity).
        //
        // Les deux colonnes d'utilisateur n'ont pas la même provenance, et c'est délibéré :
        // `created_by_id` est de l'**audit**, il vient de l'acteur courant et l'appelant ne peut
        // pas le dicter ; `owner_id` est une **assignation métier**, donc une décision de la
        // couche appelante (formulaire, plus tard valeur par défaut d'entité) — le repository ne
        // lui substitue pas l'acteur courant, ce serait rejouer l'équation créateur = assigné
        // écartée par l'ADR n°13. Vide, il rend l'enregistrement *invisible* dès que le filtre
        // ACL existera (ADR n°16).
        $write = [
            'created_at' => $now,
            'updated_at' => $now,
            'owner_id' => $record->ownerId(),
            'created_by_id' => $this->actor->id(),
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

        $record->validateChangesAgainst($definition);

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
     * Colonnes lues. Sans projection, `*` — comme `find()`. Avec projection, les champs demandés
     * **plus toutes les colonnes système** : sans `id` ni horodatages, aucun `Record` complet ne
     * peut être reconstruit.
     */
    private function selection(Table $table, EntityDefinition $definition, RecordQuery $query): string
    {
        if (null === $query->fields) {
            return \sprintf('%s.*', self::ALIAS);
        }

        $columns = [];
        foreach ($table->getColumns() as $column) {
            $name = $column->getObjectName()->toString();

            // Est système ce que la définition ne déclare pas (ADR n°19) : aucune liste dupliquée.
            if (null === $definition->field($name) || \in_array($name, $query->fields, true)) {
                $columns[] = \sprintf('%s.%s', self::ALIAS, $name);
            }
        }

        return implode(', ', $columns);
    }

    /**
     * Clause `WHERE` complète : les conditions métier (cumulées en `ET`) puis, toujours, le filtre
     * d'accès.
     *
     * Sémantique `NULL` conservée telle quelle : `Equals` sur `null` devient `IS NULL` (sans quoi
     * `= NULL` ne rendrait jamais rien), et `NotEquals` sur une valeur exclut aussi les lignes
     * nulles — SQL considère la comparaison *inconnue*, pas fausse. C'est la même règle qui fonde
     * l'ADR n°16, on ne la contredit pas ici.
     *
     * @return array{string, array<string, mixed>, array<string, string>} SQL, paramètres, types DBAL
     *
     * @throws TypesException
     */
    private function conditions(EntityDefinition $definition, Table $table, RecordQuery $query): array
    {
        $sql = [];
        $params = [];
        $types = [];

        foreach ($query->filters as $index => $filter) {
            $column = \sprintf('%s.%s', self::ALIAS, $filter->field);
            $parameter = \sprintf('f%d', $index);

            if (null === $filter->value) {
                $sql[] = \sprintf('%s IS %sNULL', $column, Operator::Equals === $filter->operator ? '' : 'NOT ');

                continue;
            }

            $sql[] = \sprintf('%s %s :%s', $column, self::comparison($filter->operator), $parameter);
            $params[$parameter] = $filter->value;
            $types[$parameter] = Type::lookupName($table->getColumn($filter->field)->getType());
        }

        $access = $this->accessFilter->condition($definition, self::ALIAS);
        $sql[] = \sprintf('(%s)', $access->sql);

        return [
            implode(' AND ', $sql),
            [...$params, ...$access->parameters],
            [...$types, ...$access->types],
        ];
    }

    private static function comparison(Operator $operator): string
    {
        return match ($operator) {
            Operator::Equals => '=',
            Operator::NotEquals => '<>',
            Operator::GreaterThanOrEqual => '>=',
            Operator::LessThanOrEqual => '<=',
        };
    }

    /**
     * `ORDER BY` puis la tranche.
     *
     * `id` clôt toujours le tri, y compris quand l'appelant n'en demande aucun : sans critère
     * départageant les ex æquo, Postgres ne garantit **aucun** ordre entre eux, et une même ligne
     * peut apparaître page 1 puis disparaître page 2. Invisible sur trois lignes de test,
     * systématique en production.
     *
     * Limite et décalage sont interpolés et non liés : ce sont des entiers déjà validés par
     * `RecordQuery`, jamais des chaînes venues de l'extérieur.
     */
    private function ordering(RecordQuery $query): string
    {
        $order = [];
        foreach ($query->sort as $sort) {
            $order[] = \sprintf('%s.%s %s', self::ALIAS, $sort->field, Direction::Desc === $sort->direction ? 'DESC' : 'ASC');
        }
        $order[] = \sprintf('%s.id ASC', self::ALIAS);

        $sql = \sprintf('ORDER BY %s', implode(', ', $order));

        if (null !== $query->limit) {
            $sql .= \sprintf(' LIMIT %d', $query->limit);
        }

        if (0 !== $query->offset) {
            $sql .= \sprintf(' OFFSET %d', $query->offset);
        }

        return $sql;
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
