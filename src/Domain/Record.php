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

namespace App\Domain;

use OutOfBoundsException;

/**
 * Instance d'une entité définie par métadonnées : une identité (absente tant que non persistée)
 * et un sac de valeurs indexé par nom de champ.
 *
 * Volontairement « bête » : il ignore son EntityDefinition, la distinction champ système / métier
 * et jusqu'à son nom d'entité. C'est le repository, qui détient les métadonnées, qui valide et
 * applique la politique des champs système. Zéro dépendance framework.
 *
 * *Entity* mutable (pas Value Object) : identité stable, valeurs modifiables via `set()`. Il retient
 * son état d'origine (`$original`) pour répondre `changes()` — les champs modifiés depuis le
 * chargement, socle du dirty-tracking (UPDATE minimal, futurs events « champ X a changé »).
 */
final class Record
{
    /**
     * @param array<string, mixed> $values   état courant
     * @param array<string, mixed> $original état au chargement (vide pour un enregistrement neuf)
     */
    private function __construct(
        public readonly ?int $id,
        private array $values,
        private array $original,
    ) {
    }

    /**
     * Enregistrement neuf, pas encore persisté (sans identité). L'id et les champs système (dates,
     * propriété) sont posés par le repository à l'écriture. Aucun état d'origine : tout est « neuf ».
     *
     * @param array<string, mixed> $values
     */
    public static function new(array $values): self
    {
        return new self(null, $values, []);
    }

    /**
     * Enregistrement rechargé depuis la persistance : identité connue, valeurs telles que lues
     * (métier et système confondus). L'origine = l'état chargé → propre, `changes()` vide.
     *
     * @param array<string, mixed> $values
     */
    public static function persisted(int $id, array $values): self
    {
        return new self($id, $values, $values);
    }

    public function has(string $field): bool
    {
        return \array_key_exists($field, $this->values);
    }

    public function get(string $field): mixed
    {
        if (!\array_key_exists($field, $this->values)) {
            throw new OutOfBoundsException(\sprintf('Champ "%s" absent de l\'enregistrement.', $field));
        }

        return $this->values[$field];
    }

    /** Modifie une valeur (mutation d'entité). L'identité et l'état d'origine ne bougent pas. */
    public function set(string $field, mixed $value): void
    {
        $this->values[$field] = $value;
    }

    /**
     * Champs modifiés depuis le chargement : ceux dont la valeur courante diffère de l'origine.
     * Comparaison par valeur via `<=>` (spaceship, 0 = égal) — deux dates égales mais d'instances
     * distinctes ne comptent pas comme un changement, sans connaître les types base.
     *
     * @return array<string, mixed> nom → nouvelle valeur
     */
    public function changes(): array
    {
        $changes = [];
        foreach ($this->values as $field => $value) {
            if (!\array_key_exists($field, $this->original) || 0 !== ($this->original[$field] <=> $value)) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return $this->values;
    }
}
