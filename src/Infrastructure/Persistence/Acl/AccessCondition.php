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

namespace App\Infrastructure\Persistence\Acl;

/**
 * Fragment SQL qu'une source d'accès ajoute à la disjonction, avec ce qu'il faut pour l'exécuter.
 *
 * Les types sont obligatoires et non déductibles : lié sans type, un identifiant d'utilisateur
 * part en texte et Postgres refuse `bigint = text`.
 */
final readonly class AccessCondition
{
    /**
     * @param string                $sql        expression booléenne, paramètres **nommés** uniquement
     * @param array<string, mixed>  $parameters valeurs, indexées par nom de paramètre
     * @param array<string, string> $types      nom du type DBAL de chaque paramètre, même indexation
     */
    public function __construct(
        public string $sql,
        public array $parameters = [],
        public array $types = [],
    ) {
    }
}
