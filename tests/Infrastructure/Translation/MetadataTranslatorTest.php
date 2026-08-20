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

namespace App\Tests\Infrastructure\Translation;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Infrastructure\Translation\MetadataTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * Ce qui est protégé ici, c'est le **repli** : sans lui, une clé absente s'afficherait telle
 * quelle à l'écran (« visite.field.tarif.label »), `trans()` n'ayant pas de valeur par défaut.
 */
final class MetadataTranslatorTest extends TestCase
{
    public function testResolvesDeclaredLabels(): void
    {
        $translator = $this->translator([
            'visite.label' => 'Visite guidée',
            'visite.label_plural' => 'Visites guidées',
            'visite.field.capacite.label' => 'Capacité',
        ]);
        $definition = $this->definition();

        self::assertSame('Visite guidée', $translator->label($definition));
        self::assertSame('Visites guidées', $translator->labelPlural($definition));
        self::assertSame('Capacité', $translator->fieldLabel($definition, $definition->fields()['capacite']));
    }

    public function testFallsBackToTechnicalNameWhenKeyIsMissing(): void
    {
        $translator = $this->translator([]);
        $definition = $this->definition();

        self::assertSame('visite', $translator->label($definition));
        self::assertSame('capacite', $translator->fieldLabel($definition, $definition->fields()['capacite']));
    }

    /** Sans pluriel déclaré, le singulier traduit — pas un pluriel fabriqué. */
    public function testPluralFallsBackToSingularLabel(): void
    {
        $translator = $this->translator(['visite.label' => 'Visite guidée']);

        self::assertSame('Visite guidée', $translator->labelPlural($this->definition()));
    }

    public function testListsMissingKeys(): void
    {
        $translator = $this->translator(['visite.label' => 'Visite guidée']);

        self::assertSame(
            ['visite.label_plural', 'visite.field.capacite.label'],
            $translator->missingKeys([$this->definition()]),
        );
    }

    /** @param array<string, string> $messages */
    private function translator(array $messages): MetadataTranslator
    {
        $translator = new Translator('fr');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', $messages, 'fr', MetadataTranslator::DOMAIN);

        return new MetadataTranslator($translator, $translator);
    }

    private function definition(): EntityDefinition
    {
        return new EntityDefinition('visite', [
            new FieldDefinition('capacite', FieldType::Integer),
        ]);
    }
}
