<?php

declare(strict_types=1);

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
