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

use DateTimeImmutable;
use OutOfBoundsException;

/**
 * Instance d'une entité définie par métadonnées : une identité, des attributs système et un sac
 * de valeurs **métier** indexé par nom de champ.
 *
 * Les deux mondes sont séparés (ADR n°19). `values()` ne contient que du métier — ce qu'une
 * `EntityDefinition` sait valider et ce qu'un formulaire piloté par métadonnées sait afficher.
 * Les attributs système ont chacun leur accesseur typé : ils ne se déclarent pas, ne se
 * renomment pas, et ne doivent jamais transiter par `set()`.
 *
 * Ne connaît toujours ni son `EntityDefinition` ni son nom d'entité : c'est la définition qui
 * sait valider un enregistrement, pas l'inverse. Zéro dépendance framework.
 *
 * *Entity* mutable : identité stable, valeurs modifiables. Retient son état d'origine pour
 * répondre `changes()` — socle du dirty-tracking (UPDATE minimal, futurs events « champ X a
 * changé »). `owner_id` est le seul attribut système mutable : la réassignation d'un
 * enregistrement est une opération courante, son suivi est donc distinct (`ownerChanged()`).
 */
final class Record
{
    /**
     * @param array<string, mixed> $values   état courant (métier)
     * @param array<string, mixed> $original état au chargement (vide pour un enregistrement neuf)
     */
    private function __construct(
        public readonly ?int $id,
        private array $values,
        private readonly array $original,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
        public readonly ?int $createdById,
        private ?int $ownerId,
        private readonly ?int $originalOwnerId,
    ) {
    }

    /**
     * Enregistrement neuf, pas encore persisté. Les horodatages et le créateur sont posés par le
     * repository à l'écriture ; le responsable peut l'être ici via `assignOwner()`.
     *
     * @param array<string, mixed> $values valeurs métier
     */
    public static function new(array $values): self
    {
        return new self(null, $values, [], null, null, null, null, null);
    }

    /**
     * Enregistrement rechargé depuis la persistance : identité connue, attributs système lus tels
     * quels. L'origine = l'état chargé → propre, `changes()` vide.
     *
     * @param array<string, mixed> $values valeurs métier uniquement
     */
    public static function persisted(
        int $id,
        array $values,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
        ?int $ownerId = null,
        ?int $createdById = null,
    ): self {
        return new self($id, $values, $values, $createdAt, $updatedAt, $createdById, $ownerId, $ownerId);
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

    /** Modifie une valeur métier. L'identité, les attributs système et l'origine ne bougent pas. */
    public function set(string $field, mixed $value): void
    {
        $this->values[$field] = $value;
    }

    /**
     * Responsable assigné — base du niveau ACL `own`. `null` signifie **invisible**, jamais
     * « visible par tous » (ADR n°16).
     */
    public function ownerId(): ?int
    {
        return $this->ownerId;
    }

    public function assignOwner(?int $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    /** Suivi à part de `changes()` : une réassignation seule doit déclencher l'écriture. */
    public function ownerChanged(): bool
    {
        return $this->ownerId !== $this->originalOwnerId;
    }

    /**
     * Champs **métier** modifiés depuis le chargement. Comparaison par valeur via `<=>` — deux
     * dates égales mais d'instances distinctes ne comptent pas comme un changement, sans avoir
     * à connaître les types base.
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

    /** @return array<string, mixed> valeurs métier uniquement */
    public function values(): array
    {
        return $this->values;
    }
}
