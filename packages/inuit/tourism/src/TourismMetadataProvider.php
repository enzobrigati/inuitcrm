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

namespace Inuit\Tourism;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Domain\Metadata\MetadataProviderInterface;

/**
 * Métadonnées livrées par le module Tourisme.
 *
 * Cobaye du premier slice : l'entité Visite (guidée), qui exerce plusieurs types de champ.
 */
final class TourismMetadataProvider implements MetadataProviderInterface
{
    public function entities(): iterable
    {
        return [
            new EntityDefinition('visite', [
                new FieldDefinition('date', FieldType::Date),
                new FieldDefinition('capacite', FieldType::Integer),
                new FieldDefinition('langue', FieldType::String),
                new FieldDefinition('tarif', FieldType::Money, nullable: true),
            ]),
        ];
    }
}
