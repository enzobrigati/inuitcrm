# Écrire un module

> Comment un module livre des entités et leurs libellés. Le *pourquoi* de chaque choix vit
> dans l'ADR n°24 de `architecture.md` ; ici, seulement le mode d'emploi.

## Ce qu'est un module

Un **bundle Symfony**, ni plus ni moins. C'est le bundle qui fait découvrir par Symfony les
ressources du module — `translations/`, `templates/` — **sans que le noyau ait à le nommer**.

Pendant le développement, les modules vivent dans `packages/` (`type: path` + symlink,
déclaré dans le `composer.json` racine). C'est un **atelier**, pas une architecture : un module
en sortira vers son propre dépôt le jour où il devra vivre hors du repo, sans changement de code.

## Structure

```
packages/<vendor>/<module>/
├── composer.json                  # type: symfony-bundle
├── config/services.yaml           # services du module
├── src/
│   ├── <Nom>Bundle.php            # extends AbstractBundle
│   └── ...                        # le code du module
└── translations/metadata.fr.yaml  # libellés — découvert tout seul
```

`AbstractBundle::getPath()` remonte de **deux crans** depuis la classe du bundle : celle-ci doit
donc vivre dans `src/`, et `translations/` à la racine du package.

## Les trois fichiers de plomberie

**1. `composer.json`** — `"type": "symfony-bundle"`, autoload PSR-4 vers `src/`.

**2. La classe du bundle** — elle ne fait qu'importer sa configuration de services.
`AbstractBundle` n'en charge **aucune** d'office (`BundleExtension::load()` n'appelle que
`loadExtension()`), l'import est donc explicite :

```php
final class TourismBundle extends AbstractBundle
{
    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('../config/services.yaml');
    }
}
```

**3. `config/services.yaml`** — miroir exact de celui du noyau. Autodécouverte, pas énumération :

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true          # ← indispensable, voir plus bas

    <Vendor>\<Module>\:
        resource: '../src/'
        exclude:
            - '../src/<Nom>Bundle.php'
```

Puis une ligne dans `config/bundles.php` (Symfony Flex l'ajoute pour toi au `composer require`).

## Livrer des entités

Implémenter `MetadataProviderInterface`. **C'est tout — il n'y a aucun tag à déclarer :**

```php
final class TourismMetadataProvider implements MetadataProviderInterface
{
    public function entities(): iterable
    {
        return [
            new EntityDefinition('visite', [
                new FieldDefinition('date', FieldType::Date),
                new FieldDefinition('tarif', FieldType::Money, nullable: true),
            ]),
        ];
    }
}
```

Le tag `crm.metadata_provider` est posé par `Kernel::build()` pour **tout** service implémentant
l'interface, quel que soit le fichier qui le définit. Un module n'a donc jamais à connaître les
noms de tags internes du noyau — seule condition : `autoconfigure: true`, déjà dans les
`_defaults` ci-dessus.

Même mécanique pour `AccessConstraint` (sources d'accès de l'ACL) → `crm.access_constraint`.

Après ajout ou modification d'une entité : `bin/console crm:rebuild [--dry-run]`.

## Livrer des libellés

**Aucune définition ne porte de texte.** Les clés se dérivent des noms, le module fournit le
catalogue `metadata` :

```yaml
# translations/metadata.fr.yaml
visite.label:                    Visite guidée
visite.label_plural:             Visites guidées
visite.field.capacite.label:     Capacité
```

| Clé | Dérivée par |
|---|---|
| `<entité>.label` | `EntityDefinition::labelKey()` |
| `<entité>.label_plural` | `EntityDefinition::labelPluralKey()` |
| `<entité>.field.<champ>.label` | `EntityDefinition::fieldLabelKey()` |

`.label` est un **suffixe** : `.help`, `.placeholder` et les libellés d'options viendront s'y
ajouter sans toucher aux métadonnées.

**Une clé absente ne casse rien** — l'affichage retombe sur le nom technique. C'est le défaut
de la séparation structure/libellé : silencieux. `crm:rebuild` liste donc les clés manquantes
à chaque exécution, sans bloquer.

Dans un template, jamais `|trans` directement (il ne sait pas retomber sur le nom technique) :

```twig
{{ entity_label(definition) }}  {{ entity_label_plural(definition) }}
{{ field_label(definition, field) }}
```

## Découvert automatiquement, ou pas

| | |
|---|---|
| `translations/` | ✅ automatique |
| `templates/` → `@<Nom>Bundle/…` | ✅ automatique |
| `config/services.yaml` | ❌ à importer dans `loadExtension()` |
| Migrations Doctrine | ❌ `doctrine_migrations.migrations_paths` (sans objet : les entités dynamiques passent par `crm:rebuild`) |
| Entités ORM | ❌ `doctrine.orm.mappings` (sans objet : les modules livrent des métadonnées) |

## Limites connues

- **Composer n'isole rien.** L'autoloader est unique : un module peut appeler n'importe quelle
  classe du noyau sans que rien ne bronche. `packages/` rend une dépendance *déclarable*, pas
  *effective* — l'isolation réelle demandera deptrac ou une règle PHPStan.
- **Un module ne peut pas déclarer sa dépendance au noyau**, celui-ci n'étant pas un package.
  `inuit/tourism` dépend de `App\Domain\Metadata\*` sans pouvoir l'écrire dans son `composer.json`.
- **L'ordre des modules n'est pas déterministe.** `MetadataRegistry` écrase par nom d'entité :
  si deux modules livrent `visite`, le dernier chargé gagne, sans contrôle. Une notion de
  priorité sera nécessaire le jour de la fusion module/admin.
