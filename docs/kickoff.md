# Kickoff — squelette & premier vertical slice

> Note de démarrage pour Claude Code. Objectif : poser une base propre, puis traverser toute
> la stack sur l'entité `Visite guidée`. Voir `CLAUDE.md` et `docs/architecture.md`.

## Phase 0 — Squelette (avant toute logique métier)

Objectif : une application Symfony 8.1 conteneurisée, propre, avec l'outillage qualité en place.

- [ ] `composer create-project` Symfony 8.1 (webapp), **PHP 8.4** sur l'hôte (extensions `pdo_pgsql`, `intl`…).
- [ ] **Dev via `symfony serve`** (PHP sur l'hôte). **Docker Compose** = **services de support
      uniquement** : `postgres`, `mailpit` (dev), `typesense` (plus tard). Pas de conteneur PHP en dev.
- [ ] **Dockerfile PHP + worker** pour **prod/CI** (parité dev/prod), même si le dev ne s'en sert pas.
- [ ] Structure en **couches** (flat) : `src/Domain`, `src/Application`, `src/Infrastructure`,
      `src/Http` (contrôleurs, Twig, HTMX) et `src/Console` (commandes CLI). Le futur `Core`
      est le premier module.
- [ ] Front : **Tailwind CSS v4**, **HTMX**, **Alpine.js**, **Iconify** câblés (AssetMapper ou build).
- [ ] Qualité : **PHPStan** (niveau max atteignable), **PHP-CS-Fixer** (PSR-12), **PHPUnit**,
      + CI minimale (lint + stan + tests).
- [ ] `bin/console`, migrations Doctrine, `.env` propre, README de démarrage.
- [ ] Mettre à jour la section **Commandes** de `CLAUDE.md` avec les commandes réelles.

**Critère de sortie Phase 0** : `docker compose up` fonctionne, la home répond, PHPStan et les
tests passent en CI.

## Phase 1 — Fondations metadata-first (minimum viable)

Juste assez de moteur de métadonnées pour porter **une** entité. Ne pas généraliser prématurément.

- [x] **Modèle de métadonnées** minimal (`Domain`) : `EntityDefinition` / `FieldDefinition` /
      `FieldType` (string, int, date, bool, money). *Relation différée à la Phase 2 (contre un
      besoin réel : `Visite → Guide`).*
- [x] **Format de métadonnées** : **code PHP** via `MetadataProviderInterface`, `EntityDefinition` comme
      format canonique ; pas de table de définitions (différée avec l'admin runtime). Cf. **ADR n°9**.
- [x] **Rebuild v0** : **apply-direct**, pas de migration versionnée (cf. **ADR n°11**). `SchemaFactory`
      (métadonnées → schéma cible) + `SchemaRebuilder` (introspection filtrée `e_*` → `Comparator` →
      SQL/apply) + commande `crm:rebuild` (`--dry-run`, garde-fou destructif via `--force`). Idempotence
      et garde-fou vérifiés contre Postgres réel. *Reste (optionnel) : test d'intégration automatisé.*
- [ ] **Couche repository pilotée par métadonnées** (DBAL) : lire/écrire un enregistrement +
      lister avec filtres, **sans classe d'entité écrite à la main**.
- [x] **`User` / `Team` / authentification** (Doctrine ORM, tables techniques hors périmètre `e_*`) :
      **prérequis dur** de l'ACL — sans utilisateur courant, pas de niveau `own` à écrire ni à tester.
      Pas d'écran d'administration : amorçage par `crm:user:create`. `Role` (ACL) reporté : il ne change
      pas la *forme* de la requête, seulement le niveau qu'on lui passe. Cf. **ADR n°17-18, 20**.
      `CurrentActor` branché : `insert()` estampille `created_by_id` (audit) ; `owner_id` reste
      l'affaire de l'appelant — le repository ne devine jamais l'assignation (**ADR n°21**).
- [ ] **ACL minimale** : record-level `own`/`team`/`all` injectée dans la requête de liste
      (même si un seul niveau est réellement branché au début). Filtre écrit comme **disjonction
      extensible** de sources d'accès — seule partie non rétro-fittable (ADR n°14).

## Phase 2 — Le vertical slice `Visite guidée`

L'entité vient d'un **module** (métadonnées versionnées) — **pas** encore de création par l'admin.

- [ ] Métadonnées de `Visite guidée` : `date`, `capacité`, `langue`, `tarif`, relation → `Guide`.
      *Les champs scalaires existent déjà (cobaye `visite` de la Phase 1) ; reste la relation → `Guide` + l'UI.*
- [ ] `rebuild` → table réelle.
- [~] **Liste filtrable** (Twig + HTMX) : colonnes, tri et pagination ✅ (`/e/{entity}`, composant
      `record_table`, état dans l'URL — **ADR n°23**). Le filtre d'accès traverse déjà la requête,
      avec une source ouverte déclarée. *Reste : les **filtres** — repris après le formulaire, la
      lecture n'ayant pas à être raffinée tant que l'écriture n'est pas traversée ; et les vrais
      contributeurs d'accès (`own`, puis `team` avec la satellite).*
- [ ] **Formulaire** création/édition (Twig + HTMX) piloté par les métadonnées.
- [ ] Tests sur : rebuild, repository, filtrage ACL.

**Critère de sortie Phase 2** : on crée/édite/liste des `Visite guidée` de bout en bout, via une
entité 100 % définie par métadonnées, avec ACL. 

## Point de décision (à remonter côté Projet claude.ai)

À la fin du slice, trancher **ADR n°1** (cf. `docs/architecture.md` §10) : la couche DBAL
metadata-first est-elle agréable, ou faut-il ajuster la stratégie de persistance ? **Décider ici,
avant** d'empiler dashboards, workflows, emails, etc.

## Rappels (garde-fous)

- Ne pas construire le méta-système complet avant que ce slice fonctionne.
- Ne pas exposer d'API publique de modules maintenant.
- Ne pas démarrer la fusion module/admin (ADR n°2) dans ce premier lot : **module-only**.
- Toute décision structurante → consignée dans `docs/architecture.md` §10.
