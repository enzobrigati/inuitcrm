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

namespace App\Tests\Infrastructure\Persistence\Schema;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Infrastructure\Persistence\Schema\SchemaFactory;
use App\Infrastructure\Persistence\TableNaming;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;

final class SchemaFactoryTest extends TestCase
{
    public function testCreatesPrefixedTableWithSystemAndBusinessColumns(): void
    {
        $schema = $this->factory()->createSchema([$this->visite()]);

        self::assertTrue($schema->hasTable('e_visite'));

        $table = $schema->getTable('e_visite');

        self::assertCount(10, $table->getColumns()); // 6 système + 4 métier
        foreach (['id', 'created_at', 'updated_at', 'owner_id', 'created_by_id', 'team_id', 'date', 'capacite', 'langue', 'tarif'] as $column) {
            self::assertTrue($table->hasColumn($column), "colonne manquante : {$column}");
        }
    }

    public function testReferencesUsersTableFromAclColumns(): void
    {
        $table = $this->factory()->createSchema([$this->visite()])->getTable('e_visite');

        $referenced = array_map(
            static fn ($fk): string => $fk->getReferencedTableName()->getUnqualifiedName()->getValue(),
            $table->getForeignKeys(),
        );

        // FK vers une table hors périmètre « e_ » : vérifié inoffensif pour le rebuild (ADR n°13).
        self::assertSame(['users', 'users'], array_values($referenced));
    }

    public function testMapsFieldTypesToColumnTypes(): void
    {
        $table = $this->factory()->createSchema([$this->visite()])->getTable('e_visite');

        self::assertSame(Types::DATE_IMMUTABLE, Type::lookupName($table->getColumn('date')->getType()));
        self::assertSame(Types::INTEGER, Type::lookupName($table->getColumn('capacite')->getType()));
        self::assertSame(Types::STRING, Type::lookupName($table->getColumn('langue')->getType()));
        self::assertSame(Types::BIGINT, Type::lookupName($table->getColumn('tarif')->getType())); // money = centimes
        self::assertSame(Types::BIGINT, Type::lookupName($table->getColumn('id')->getType()));
    }

    public function testNullabilityFollowsDefinition(): void
    {
        $table = $this->factory()->createSchema([$this->visite()])->getTable('e_visite');

        self::assertTrue($table->getColumn('date')->getNotnull());
        self::assertFalse($table->getColumn('tarif')->getNotnull());
    }

    public function testHasPrimaryKeyOnId(): void
    {
        $table = $this->factory()->createSchema([$this->visite()])->getTable('e_visite');

        self::assertNotNull($table->getPrimaryKeyConstraint());
    }

    public function testRejectsBusinessFieldCollidingWithSystemColumn(): void
    {
        $definition = new EntityDefinition('visite', [
            new FieldDefinition('owner_id', FieldType::Integer),
        ]);

        $this->expectException(InvalidDefinition::class);

        $this->factory()->createSchema([$definition]);
    }

    private function factory(): SchemaFactory
    {
        return new SchemaFactory(new TableNaming());
    }

    private function visite(): EntityDefinition
    {
        return new EntityDefinition('visite', [
            new FieldDefinition('date', FieldType::Date),
            new FieldDefinition('capacite', FieldType::Integer),
            new FieldDefinition('langue', FieldType::String),
            new FieldDefinition('tarif', FieldType::Money, nullable: true),
        ]);
    }
}
