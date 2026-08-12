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

namespace App\Domain\Query;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Query\Exception\InvalidQuery;
use InvalidArgumentException;

/**
 * Ce qu'un appelant demande à une liste : des conditions, un ordre, une tranche, et le choix
 * des colonnes lues. Objet de `Domain` — aucune notion de SQL, c'est le repository qui traduit.
 *
 * Un objet plutôt qu'un sac de tableaux : c'est cette structure que le contrôleur remplira depuis
 * une requête HTTP, et un `array<string, mixed>` n'y garantirait ni le nom des champs, ni le type
 * des valeurs, ni la validité d'un sens de tri.
 *
 * Le nom des champs n'est vérifié qu'au contact d'une définition d'entité, par
 * {@see validateAgainst()} : c'est une mesure de **sécurité**, pas de confort — une valeur passe
 * en paramètre lié, un nom de colonne est concaténé dans le SQL.
 */
final readonly class RecordQuery
{
    /**
     * @param list<Filter>      $filters conditions cumulées (ET)
     * @param list<Sort>        $sort    critères appliqués dans l'ordre donné
     * @param list<string>|null $fields  projection ; `null` = tous les champs métier
     */
    public function __construct(
        public array $filters = [],
        public array $sort = [],
        public ?array $fields = null,
        public ?int $limit = null,
        public int $offset = 0,
    ) {
        if (null !== $limit && $limit < 1) {
            throw new InvalidArgumentException(\sprintf('La limite doit valoir au moins 1, %d donné.', $limit));
        }

        if ($offset < 0) {
            throw new InvalidArgumentException(\sprintf('Le décalage ne peut pas être négatif, %d donné.', $offset));
        }

        if ([] === $fields) {
            // Une projection vide donnerait un `Record` sans aucune valeur métier — presque
            // sûrement l'oubli d'un appelant plutôt qu'une demande. `null` dit « tout ».
            throw new InvalidArgumentException('Projection vide : passer `null` pour lire tous les champs.');
        }
    }

    /**
     * Vérifie que chaque champ cité — filtre, tri, projection — est déclaré par l'entité visée.
     *
     * C'est **la requête** qui prouve sa conformité au référentiel, et non la définition qui
     * valide ses visiteurs : sans quoi `EntityDefinition` accumulerait une méthode par cas
     * d'usage (liste, formulaire, import, export) et grossirait au rythme de ses clients au lieu
     * de décrire une entité.
     *
     * Appelée par le repository avant toute construction de SQL — donc sur le chemin obligatoire,
     * jamais laissée au bon vouloir de l'appelant.
     *
     * @throws InvalidQuery
     */
    public function validateAgainst(EntityDefinition $definition): void
    {
        foreach ($this->filters as $filter) {
            if (null === $definition->field($filter->field)) {
                throw InvalidQuery::unknownFilterField($definition->name, $filter->field);
            }
        }

        foreach ($this->sort as $sort) {
            if (null === $definition->field($sort->field)) {
                throw InvalidQuery::unknownSortField($definition->name, $sort->field);
            }
        }

        foreach ($this->fields ?? [] as $field) {
            if (null === $definition->field($field)) {
                throw InvalidQuery::unknownProjectedField($definition->name, $field);
            }
        }
    }
}
