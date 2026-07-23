<?php

declare(strict_types=1);

namespace App\Domain\Metadata;

/**
 * Contrat que tout module implémente pour livrer ses entités.
 *
 * Interface pure (aucun attribut framework) : le tag qui permet au moteur de collecter
 * les providers est déclaré dans config/services.yaml, pas ici.
 */
interface MetadataProvider
{
    /** @return iterable<EntityDefinition> */
    public function entities(): iterable;
}
