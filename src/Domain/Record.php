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

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\Exception\InvalidRecord;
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

    /**
     * Vérifie que cet enregistrement, **complet**, respecte le contrat de son entité : aucune clé
     * inconnue (typo, ou colonne système faufilée dans les valeurs métier), et chaque champ
     * `NOT NULL` présent et non nul.
     *
     * Sens de la relation : c'est l'objet **douteux** qui prouve sa conformité au référentiel, et
     * non le référentiel qui valide ses visiteurs. Une `EntityDefinition` décrit une entité ; lui
     * confier la validation de chacun de ses lecteurs (enregistrement, requête, formulaire,
     * import) la ferait grossir au rythme de ses clients.
     *
     * @throws InvalidRecord
     */
    public function validateAgainst(EntityDefinition $definition): void
    {
        foreach (array_keys($this->values) as $key) {
            if (null === $definition->field($key)) {
                throw InvalidRecord::unknownField($definition->name, $key);
            }
        }

        foreach ($definition->fields() as $field) {
            if ($field->nullable) {
                continue;
            }

            if (!$this->has($field->name) || null === $this->get($field->name)) {
                throw InvalidRecord::missingRequiredField($definition->name, $field->name);
            }
        }
    }

    /**
     * Vérifie les seules modifications en attente : chaque clé est un champ connu, et aucun champ
     * `NOT NULL` n'est ramené à null. À la différence de {@see validateAgainst()}, n'exige pas la
     * présence des requis — un update ne touche que ce qu'il déclare.
     *
     * Deux méthodes plutôt qu'un drapeau : « complet » et « partiel » sont deux contrats, pas
     * deux modes d'un même contrat.
     *
     * @throws InvalidRecord
     */
    public function validateChangesAgainst(EntityDefinition $definition): void
    {
        foreach ($this->changes() as $name => $value) {
            $field = $definition->field($name);

            if (null === $field) {
                throw InvalidRecord::unknownField($definition->name, $name);
            }

            if (!$field->nullable && null === $value) {
                throw InvalidRecord::missingRequiredField($definition->name, $name);
            }
        }
    }
}
