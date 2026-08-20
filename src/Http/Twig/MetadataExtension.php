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

namespace App\Http\Twig;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Infrastructure\Translation\MetadataTranslator;
use Twig\Attribute\AsTwigFunction;

/**
 * Expose les libellés de métadonnées aux templates.
 *
 * Un `|trans` nu ne suffirait pas : il faut retomber sur le nom technique quand la clé manque,
 * ce que `trans()` ne sait pas faire. Les templates ignorent donc et la clé et le domaine.
 */
final readonly class MetadataExtension
{
    public function __construct(
        private MetadataTranslator $translator,
    ) {
    }

    #[AsTwigFunction('entity_label')]
    public function entityLabel(EntityDefinition $entity): string
    {
        return $this->translator->label($entity);
    }

    #[AsTwigFunction('entity_label_plural')]
    public function entityLabelPlural(EntityDefinition $entity): string
    {
        return $this->translator->labelPlural($entity);
    }

    #[AsTwigFunction('field_label')]
    public function fieldLabel(EntityDefinition $entity, FieldDefinition $field): string
    {
        return $this->translator->fieldLabel($entity, $field);
    }
}
