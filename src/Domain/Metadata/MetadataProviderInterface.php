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

namespace App\Domain\Metadata;

/**
 * Contrat que tout module implémente pour livrer ses entités.
 *
 * Interface pure (aucun attribut framework) : le tag qui permet au moteur de collecter
 * les providers est déclaré dans config/services.yaml, pas ici.
 */
interface MetadataProviderInterface
{
    /** @return iterable<EntityDefinition> */
    public function entities(): iterable;
}
