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

namespace App\Infrastructure\Persistence;

use App\Domain\Metadata\EntityDefinition;

/**
 * Traduit un nom d'entité (métadonnées) en nom de table physique.
 *
 * Préfixe `e_` : isole les tables d'entités dynamiques des tables techniques
 * (users, migrations, messenger…) et délimite le périmètre que le rebuild a le droit
 * de modifier. Point unique de vérité — SchemaFactory ET repository passent par ici.
 */
final class TableNaming
{
    public const string PREFIX = 'e_';

    public function tableName(EntityDefinition $definition): string
    {
        return self::PREFIX.$definition->name;
    }
}
