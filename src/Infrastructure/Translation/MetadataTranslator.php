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

namespace App\Infrastructure\Translation;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Résout les libellés d'une métadonnée dans le catalogue `metadata`, livré par les modules.
 *
 * Seul endroit qui connaisse le domaine de traduction ; la *clé*, elle, vient du Domain.
 *
 * `trans()` n'accepte pas de valeur par défaut — il rend l'identifiant tel quel quand la clé
 * manque. On interroge donc le catalogue avant de traduire, pour retomber sur le nom technique
 * plutôt que d'afficher « visite.field.capacite.label » à l'écran.
 */
final readonly class MetadataTranslator
{
    public const string DOMAIN = 'metadata';

    public function __construct(
        private TranslatorInterface $translator,
        private TranslatorBagInterface $catalogues,
    ) {
    }

    public function label(EntityDefinition $entity): string
    {
        return $this->resolve($entity->labelKey(), $entity->name);
    }

    /** À défaut de pluriel déclaré, le singulier : mieux qu'un pluriel fabriqué à tort. */
    public function labelPlural(EntityDefinition $entity): string
    {
        return $this->resolve($entity->labelPluralKey(), $this->label($entity));
    }

    public function fieldLabel(EntityDefinition $entity, FieldDefinition $field): string
    {
        return $this->resolve($entity->fieldLabelKey($field->name), $field->name);
    }

    /**
     * Clés attendues par les métadonnées mais absentes du catalogue — le défaut connu de la
     * séparation structure/libellé : un champ ajouté sans sa ligne de traduction s'affiche
     * sous son nom technique, sans erreur. `crm:rebuild` le signale (ADR n°24).
     *
     * @param iterable<EntityDefinition> $definitions
     *
     * @return list<string>
     */
    public function missingKeys(iterable $definitions): array
    {
        $missing = [];

        foreach ($definitions as $definition) {
            foreach ($this->expectedKeys($definition) as $key) {
                if (!$this->isDefined($key)) {
                    $missing[] = $key;
                }
            }
        }

        return $missing;
    }

    /** @return list<string> */
    private function expectedKeys(EntityDefinition $definition): array
    {
        $keys = [$definition->labelKey(), $definition->labelPluralKey()];

        foreach ($definition->fields() as $field) {
            $keys[] = $definition->fieldLabelKey($field->name);
        }

        return $keys;
    }

    private function resolve(string $key, string $fallback): string
    {
        return $this->isDefined($key) ? $this->translator->trans($key, [], self::DOMAIN) : $fallback;
    }

    /** `has()` et non `defines()` : une clé servie par la locale de repli compte comme présente. */
    private function isDefined(string $key): bool
    {
        return $this->catalogues->getCatalogue()->has($key, self::DOMAIN);
    }
}
