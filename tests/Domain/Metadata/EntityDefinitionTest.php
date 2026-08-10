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

namespace App\Tests\Domain\Metadata;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidDefinition;
use App\Domain\Metadata\Exception\InvalidRecord;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Domain\Record;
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

    public function testValidateAcceptsCompleteRecord(): void
    {
        $this->expectNotToPerformAssertions();

        $this->visite()->validate(Record::new(['langue' => 'fr', 'tarif' => null]));
    }

    public function testValidateRejectsUnknownField(): void
    {
        $this->expectException(InvalidRecord::class);

        // Vaut aussi pour une colonne système : elle n'est pas un champ déclaré.
        $this->visite()->validate(Record::new(['langue' => 'fr', 'owner_id' => 1]));
    }

    public function testValidateRejectsMissingRequiredField(): void
    {
        $this->expectException(InvalidRecord::class);

        $this->visite()->validate(Record::new(['tarif' => 1500]));
    }

    /** Un update ne touche que ce qu'il déclare : l'absence d'un requis n'est pas une faute. */
    public function testValidateChangesAcceptsPartialSet(): void
    {
        $this->expectNotToPerformAssertions();

        $this->visite()->validateChanges(['tarif' => 2000]);
    }

    public function testValidateChangesRejectsNullOnRequiredField(): void
    {
        $this->expectException(InvalidRecord::class);

        $this->visite()->validateChanges(['langue' => null]);
    }

    private function visite(): EntityDefinition
    {
        return new EntityDefinition('visite', [
            new FieldDefinition('langue', FieldType::String),
            new FieldDefinition('tarif', FieldType::Money, nullable: true),
        ]);
    }
}
