# CLAUDE.md — CRM maison

> Fichier lu automatiquement par Claude Code à chaque session. Il fixe la stack, les
> principes d'architecture et les règles de travail. Le détail vit dans `docs/architecture.md`.

## Le projet en une phrase

Plateforme CRM **modulable et pilotable via l'admin**, extensible par **modules de code**,
sur base Symfony. Première instance métier : office de tourisme (Tiers/Comptes, Contacts,
Guides, Visites guidées, Visites de groupe). Objectif directeur : **flexibilité** — ne jamais
être bloqué par le modèle de données.

## Stack (imposée)

- **PHP 8.4+** (requis par Symfony 8.1)
- **Symfony 8.1** (release standard, support jusqu'à ~janv. 2027 — à réévaluer avant une version de prod)
- **PostgreSQL** (types riches, `jsonb`, index GIN — meilleur allié d'un schéma évolutif)
- **Doctrine DBAL + ORM** (voir la frontière de persistance ci-dessous)
- **Symfony Messenger** dès le départ (asynchrone : indexation, emails, workflows, notifications)
- **Front** : Twig + **HTMX** + **Alpine.js**, **Tailwind CSS v4**, **Iconify**. Éviter tout framework front lourd.
- **Recherche** : **Typesense** (intégré plus tard, pas dans le premier lot)
- **Dev** : `symfony serve` (PHP tourne sur l'hôte, PHP 8.4). Docker Compose ne porte que les
  **services de support** : postgres, mailpit, typesense (plus tard). Le worker Messenger tourne
  sur l'hôte en dev (`symfony console messenger:consume`).
- **Prod / CI** : conteneurisée (Dockerfile PHP + worker), pour un déploiement rapide multi-services
  et éviter l'écart dev/prod.

## Principes d'architecture (non négociables)

1. **Tout est métadonnée.** Une entité et ses champs ne sont jamais codés à la main. Ils sont
   définis par des métadonnées déclaratives. L'**admin UI écrit** des métadonnées ; un **module
   livre** des métadonnées. Les deux produisent le même artefact → tout ce qui est faisable en
   code l'est dans l'UI, et inversement.
2. **Métadonnées → *rebuild* → schéma réel.** Une étape explicite de *rebuild* diffe les
   métadonnées contre le schéma, génère les migrations et met à jour la couche d'accès. On
   garde de **vraies colonnes/index**. **Pas d'EAV** comme colonne vertébrale.
3. **Frontière de persistance :**
   - **Doctrine ORM** pour le modèle technique de la plateforme (users, rôles, équipes,
     définitions de métadonnées, registre des modules, jobs).
   - **Doctrine DBAL + une couche « repository » pilotée par métadonnées** (mini-ORM maison)
     pour les **entités métier dynamiques**. On **ne génère pas** de classes Doctrine ORM au
     runtime (partie la plus fragile — raison pour laquelle EspoCRM a son propre ORM).
   - ⚠️ Cette frontière est à **valider par le premier vertical slice**, pas sur le papier.
4. **ACL conçue tôt.** Rôles + équipes + record-level (`own`/`team`/`all`) + field-level prévu.
   Le filtrage record-level s'injecte **dans la requête** (query builder), jamais en
   post-traitement. Touche chaque requête → jamais rétro-fitté.
5. **Couches** : `Domain` (métadonnées, entités, règles — zéro dépendance framework) →
   `Application` (cas d'usage / handlers) → `Infrastructure` (Doctrine, DBAL, Typesense,
   Mailer, Messenger). **Canaux de livraison à plat, en frères** : **`Http`** (contrôleurs,
   Twig, HTMX, API) et **`Console`** (commandes CLI, ex. `crm:rebuild`). Pas d'umbrella `UI`.

## Modularité (règles)

- **Le noyau (`Core`) se traite comme le premier module.** Core et module « Tourisme »
  utilisent exactement les mêmes mécanismes d'enregistrement (dogfooding).
- **Tout module est un bundle Symfony** (ADR n°24). C'est le bundle qui fait découvrir
  `translations/`, `templates/` et les services d'un module **sans que le noyau le nomme** —
  un registre maison aurait été une API prématurée, le bundle est un contrat déjà existant.
  Les tags (`crm.metadata_provider`, `crm.access_constraint`) se posent dans `Kernel::build()`
  via `registerForAutoconfiguration()` : un `_instanceof` ne couvre pas les services d'un bundle.
- Un module **ne se branche jamais** sur le noyau en héritant d'une de ses classes concrètes :
  events, services tagués ou **décoration**. Motif : l'héritage est *exclusif*, deux modules ne
  peuvent pas étendre le même point. Ailleurs il est normal (classes de base du framework,
  hiérarchies de valeurs internes à une couche) — le code hérite d'`AbstractBundle`,
  d'`AbstractController` et de `Command` sans que ce soit une entorse.
- **Une seule application Symfony.** Les modules vivent dans l'atelier `packages/`
  (`type: path` + symlink) : poste de travail, pas architecture — un module en sortira vers son
  propre dépôt le jour où il doit vivre hors du repo, sans changement de code.
  ⚠️ Composer **n'isole rien** (autoloader unique) : `packages/` rend une dépendance déclarable,
  pas effective. L'isolation réelle demandera deptrac ou une règle PHPStan.
- **Ne pas exposer d'API publique de modules** avant d'avoir écrit soi-même 2-3 modules et
  senti les vrais joints. Stabiliser un contrat trop tôt = dette.
- **Mode d'emploi : `docs/modules.md`** — structure d'un module, livraison d'entités et de
  libellés, ce que Symfony découvre seul et ce qu'il faut déclarer, limites connues.

## Décisions prises (ADR)

- **Libellés hors métadonnées** : aucune définition ne porte de texte. Les clés de traduction
  se **dérivent** des noms (`visite.field.capacite.label`) et le module livre son catalogue
  `metadata`. Corollaire : `crm:rebuild` signale les clés manquantes, et l'affichage retombe
  sur le nom technique plutôt que d'afficher une clé (ADR n°24).
- **Chaque office aura son dépôt** forké du skeleton (modèle Sylius/Sulu). Conséquence assumée :
  les métadonnées d'un module sont une **API publique avec des données derrière** — le vrai
  déclencheur du « pas d'API publique trop tôt » est le deuxième **office**, pas le deuxième module.
- **Création d'entités = les deux** : entités structurantes livrées par **modules**
  (métadonnées versionnées dans Git) **ET** création par **admin en prod** (métadonnées en
  base). Ces deux sources devront coexister (priorité, fusion, migration) — **mais pas dans
  le premier slice** : on commence par des entités livrées par module uniquement.

## Décisions ouvertes

Voir la table ADR dans `docs/architecture.md` §10 (persistance dynamique, fusion module/admin,
versionnage des métadonnées, licence, nom de code).

## Règles de travail pour l'assistant

- **Ne pas construire le méta-système avant le premier vertical slice.** On traverse d'abord
  toute la stack sur **une** entité (`Visite guidée`), puis on généralise. Cf. `docs/kickoff.md`.
- Toute décision d'architecture structurante → la consigner dans `docs/architecture.md` (§10 ADR).
- Respecter la frontière de persistance ci-dessus ; si elle frotte pendant le slice, le
  signaler et proposer un ajustement **avant** d'empiler du code dessus.
- Ne pas introduire de framework front lourd, ni de dépendance qui contredit la stack imposée,
  sans le justifier explicitement.
- **Challenger, pas valider.** Ne jamais approuver une décision (archi ou autre) par défaut.
  D'accord → apporter des arguments **indépendants**, pas un écho. En désaccord → le dire
  frontalement et pourquoi. Point discutable → exposer la position adverse dans sa forme la plus
  forte. Cohérent/fondé/complet, pas « bien/mal ». Pas de centrisme mou.
- **Accompagner, pas se substituer.** Expliquer le *pourquoi* avant/pendant le code ; l'utilisateur
  doit comprendre les tenants et aboutissants. **Définir chaque terme technique à sa première
  apparition** ; séparer le *concept* (à comprendre pour piloter) du *détail d'implémentation*
  (pris un par un au moment de coder) — ne jamais empiler du jargon non posé. Décomposer, laisser
  les décisions à l'utilisateur ; ne pas déverser de gros blocs finis non compris.

## Conventions

- **PHPStan** niveau max (ou le plus haut atteignable), en CI.
- **PHP-CS-Fixer**, base **PSR-12**.
- **Tests** prioritaires sur : moteur de métadonnées, persistance, ACL.
- Commits clairs (conventional commits recommandés).
- **Commentaires de code concis** : le *pourquoi* non-évident, jamais la paraphrase de la ligne.

## Commandes

```
# Environnement (dev)
docker compose up -d          # services de support : postgres, mailpit (typesense plus tard)
composer install              # dépendances PHP
bun install                   # dépendances front
bun run dev                   # assets en watch (Vite)
symfony serve -d              # serveur web local (PHP sur l'hôte)
symfony console messenger:consume async -vv   # worker (sur l'hôte en dev)

# Symfony
bin/console cache:clear
bin/console doctrine:migrations:migrate   # tables techniques (users, teams, messenger)
bin/console crm:rebuild [--dry-run] [--force]   # entités dynamiques — TOUJOURS après migrate
composer db:test    # prépare la base de test (création + migrations) ; make db-test

# Qualité
composer cs         # PHP-CS-Fixer (dry-run + diff)
composer cs:fix     # PHP-CS-Fixer (applique)
composer phpstan    # PHPStan (niveau max ; extension phpstan-symfony)
composer qa         # cs + phpstan + phpunit
bin/phpunit         # tests

# Prod / conteneurs
docker build --target app -t crm-app .        # image FrankenPHP (web + worker)
docker compose -f compose.prod.yaml up -d     # app + worker + postgres
```

## Références à étudier

- **Sylius** — GridBundle (tableaux dynamiques filtrables = notre besoin), ResourceBundle, système de plugins.
- **EspoCRM** — modèle metadata-first, ACL, rebuild.
- **Twenty** — UX moderne.
