<?php

declare(strict_types=1);

namespace App\Tests\Domain\Metadata;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use PHPUnit\Framework\TestCase;

final class EntityDefinitionTest extends TestCase
{
    public function testRejectsInvalidName(): void
    {
        $this->expectException(InvalidDefinition::class);

        new EntityDefinition('Visite Guidée', []); // majuscule, espace, accent
    }

    public function testRejectsDuplicateField(): void
    {
        $this->expectException(InvalidDefinition::class);

        new EntityDefinition('visite', [
            new FieldDefinition('langue', FieldType::String),
            new FieldDefinition('langue', FieldType::String),
        ]);
    }

    public function testIndexesFieldsByName(): void
    {
        $definition = new EntityDefinition('visite', [
            new FieldDefinition('langue', FieldType::String),
        ]);

        self::assertNotNull($definition->field('langue'));
        self::assertNull($definition->field('inexistant'));
        self::assertCount(1, $definition->fields());
    }
}
