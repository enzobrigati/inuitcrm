<?php

declare(strict_types=1);

namespace App\Tests\Domain\Metadata;

use App\Domain\Metadata\Exception\InvalidDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use PHPUnit\Framework\TestCase;

final class FieldDefinitionTest extends TestCase
{
    public function testRejectsInvalidName(): void
    {
        $this->expectException(InvalidDefinition::class);

        new FieldDefinition('2langues', FieldType::String); // commence par un chiffre
    }

    public function testAcceptsValidName(): void
    {
        $field = new FieldDefinition('langue_principale', FieldType::String);

        self::assertSame('langue_principale', $field->name);
    }
}
