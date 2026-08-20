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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Module Tourisme. Bundle et non simple dossier : c'est le bundle qui fait découvrir
 * `translations/` par Symfony sans que le noyau ait à nommer le module (ADR n°24).
 *
 * `getPath()` remonte de deux crans depuis cette classe → la racine du package, d'où
 * `translations/` et `templates/` sont cherchés.
 *
 * Le module porte son propre `config/services.yaml` — `AbstractBundle` n'en charge aucun
 * d'office, `BundleExtension::load()` n'appelant que `loadExtension()`.
 */
final class TourismBundle extends AbstractBundle
{
    /**
     * @param array<string, mixed> $config configuration du bundle — aucune n'est déclarée à ce stade
     */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('../config/services.yaml');
    }
}
