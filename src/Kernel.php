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

namespace App;

use App\Domain\Metadata\MetadataProviderInterface;
use App\Infrastructure\Persistence\Acl\AccessConstraint;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Tags posés au niveau du **conteneur** et non par un `_instanceof` de services.yaml : ce
     * dernier ne s'applique qu'aux services déclarés dans ce fichier, donc pas à ceux d'un
     * bundle de module. Un module qui livre un provider ou une source d'accès est ainsi tagué
     * comme le noyau, sans rien déclarer (ADR n°24).
     */
    public function build(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(MetadataProviderInterface::class)
            ->addTag('crm.metadata_provider');

        $container->registerForAutoconfiguration(AccessConstraint::class)
            ->addTag('crm.access_constraint');
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
