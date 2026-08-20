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

namespace App\Application\Metadata;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\MetadataProviderInterface;

/**
 * Agrège les entités de tous les modules branchés et les expose indexées par nom.
 *
 * Reçoit les providers via un iterable tagué (câblé dans services.yaml). Le résultat
 * est calculé une seule fois puis mémorisé.
 */
final class MetadataRegistry
{
    /** @var array<string, EntityDefinition>|null */
    private ?array $entities = null;

    /**
     * @param iterable<MetadataProviderInterface> $providers
     */
    public function __construct(
        private readonly iterable $providers,
    ) {
    }

    /** @return array<string, EntityDefinition> indexé par nom d'entité */
    public function entities(): array
    {
        if (null !== $this->entities) {
            return $this->entities;
        }

        $entities = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->entities() as $entity) {
                $entities[$entity->name] = $entity;
            }
        }

        return $this->entities = $entities;
    }

    public function entity(string $name): ?EntityDefinition
    {
        return $this->entities()[$name] ?? null;
    }
}
