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

namespace App\Infrastructure\Persistence\Schema;

/**
 * Résultat d'un diff métadonnées ↔ base : le SQL qui amènerait la base à l'état cible,
 * et la liste des opérations destructrices (DROP) qu'il contient.
 *
 * Le SQL est celui du diff *complet* ; `$destructive` n'en est qu'une lecture lisible,
 * servant à la commande pour décider d'appliquer, de bloquer, ou d'afficher (dry-run).
 */
final readonly class RebuildPlan
{
    /**
     * @param list<string> $statements  SQL amenant la base à l'état cible (ordre d'exécution)
     * @param list<string> $destructive descriptions lisibles des DROP (table ou colonne) présents dans le diff
     */
    public function __construct(
        public array $statements,
        public array $destructive,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->statements;
    }

    public function hasDestructive(): bool
    {
        return [] !== $this->destructive;
    }
}
