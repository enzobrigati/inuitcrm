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

    /**
     * Les clés se dérivent des noms : rien n'est saisi, donc rien ne peut diverger du modèle
     * ni obliger l'admin à inventer un identifiant (ADR n°24).
     */
    public function testDerivesTranslationKeysFromNames(): void
    {
        $definition = new EntityDefinition('visite', [
            new FieldDefinition('capacite', FieldType::Integer),
        ]);

        self::assertSame('visite.label', $definition->labelKey());
        self::assertSame('visite.label_plural', $definition->labelPluralKey());
        self::assertSame('visite.field.capacite.label', $definition->fieldLabelKey('capacite'));
    }
}
