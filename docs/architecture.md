# CRM maison — Architecture

> Document vivant, à challenger et faire évoluer. Statut : **socle de départ**.
> Plateforme CRM modulable, pilotable via l'admin, extensible par modules de code, base Symfony.
> Première instance métier : office de tourisme (Tiers/Comptes, Contacts, Guides, Visites guidées, Visites de groupe).

---

## 1. Le principe fondateur : *tout est métadonnée*

C'est la clé qui débloque la crainte centrale : ne jamais être coincé par le modèle de données.

Une entité et ses champs ne sont **jamais** définis par du code écrit à la main. Ils sont définis par des **métadonnées** (structure déclarative : nom d'entité, champs, types, relations, contraintes). À partir de là :

- l'**admin UI** ne fait qu'**écrire** des métadonnées ;
- un **module** ne fait que **livrer** des métadonnées (+ éventuellement du code de comportement) ;
- créer `Guide` en cliquant dans l'admin ou le livrer via un module « Tourisme » produit **le même artefact**.

Conséquence : tout ce qui est faisable en code est faisable dans l'UI, et inversement (modèle EspoCRM). Les entités `Guide` / `Visite guidée` / `Visite de groupe` sont des entités **de première classe** définies par métadonnées — **pas** des « champs custom » bricolés sur un `Contact`.

### Cycle de vie : Métadonnées → *Rebuild* → Schéma réel

```
[Métadonnées]  (JSON en base et/ou fichiers de module)
      │
      ▼   étape de "rebuild" / compilation
[Schéma physique réel]  (vraies tables, vraies colonnes, vrais index)
      +
[Couche de persistance pilotée par les métadonnées]
```

Le *rebuild* est une étape explicite : il diffe les métadonnées contre le schéma existant, génère les migrations, met à jour la couche d'accès. On garde de **vraies colonnes** (perf, index, requêtes relationnelles propres) plutôt que de l'EAV — **écarté** comme colonne vertébrale.

---

## 2. Stratégie de persistance (la décision qui commande tout)

Doctrine ORM suppose une **classe PHP concrète + un mapping quasi-statique par entité**. Générer/invalider ces classes au runtime est la partie la plus fragile de ce type de projet — EspoCRM a écrit son propre ORM pour l'éviter.

**Frontière nette (à valider par un prototype, pas sur le papier) :**

| Domaine | Persistance | Pourquoi |
|---|---|---|
| **Modèle technique de la plateforme** (utilisateurs, rôles, équipes, définitions de métadonnées, registre des modules, jobs…) | **Doctrine ORM** classique | Connu à la compilation, stable, tout l'écosystème Doctrine |
| **Entités métier dynamiques** (Contact, Compte, Guide, Visite…) | **Doctrine DBAL + couche « repository » pilotée par métadonnées** (mini-ORM maison) | Vraies colonnes + index, query builder, contrôle total du schéma dynamique et du filtrage ACL, **sans** génération de classes ORM au runtime |

Ce qu'on possède en propre (le « cœur pro » qui vaut le coup) : l'hydratation, la résolution des relations, et l'injection systématique du filtrage ACL dans chaque requête. Travail borné et central.

**Base de données : PostgreSQL** (types riches, `jsonb` pour le semi-structuré ponctuel, `GIN`, meilleur allié d'un schéma évolutif).

> ⚠️ **Décision ouverte n°1** — à trancher **par le code** : le premier *vertical slice* (§8) mesure à quel point une entité 100 % métadonnées est agréable via DBAL, et confirme (ou non) qu'on n'a pas besoin de Doctrine ORM sur les entités dynamiques.

---

## 3. Modèle de permissions (à concevoir tôt, jamais après)

Le morceau le plus dur et le plus sous-estimé d'un CRM. Il touche **chaque requête** (filtrage ligne à ligne) → atroce à rétro-fitter. Conçu **en même temps** que le moteur d'entités.

- **Rôles** → jeux de permissions par entité/action (create, read, edit, delete).
- **Équipes** → regroupement d'utilisateurs, base du partage.
- **Record-level (ACL)** : `own` / `team` / `all` — filtrage injecté **dans la requête SQL**, pas en post-traitement.
- **Field-level** : prévu dans le modèle, activable plus tard.

Implémentation : **Voters** Symfony pour les décisions unitaires + une couche de **filtres de requête** (contraintes ajoutées au query builder selon l'utilisateur courant) pour les listes. La seconde est la vraie difficulté.

### 3.1 Modèle retenu (Phase 1)

**Trois plans distincts, à ne jamais confondre** :

| Plan | Défini par | Exemple | Effet sur la visibilité |
|---|---|---|---|
| Champ métier de type `User`/`Team` | Module ou admin, nom libre | « Guides affectés » | **Aucun** |
| Structure système d'ACL | Le moteur, imposée | `owner_id`, `e_<entity>__teams` | C'est *la* sécurité |
| Portée par défaut de l'entité | Métadonnée d'entité | « les Visites sont publiques » | Socle sur lequel les partages élargissent |

EspoCRM confond partiellement les deux premiers (son `assignedUser` sert à la fois de champ affiché et de base du niveau `own`). On les sépare : **un champ métier n'accorde jamais l'accès**, même s'il contient des utilisateurs. Un champ pourra un jour être *déclaré* comme vecteur d'accès (`grantsAccess`) — c'est un ajout, pas le régime par défaut.

**Structures système, présentes sur toute entité** :

- `owner_id` — le **responsable assigné**, base du niveau `own`. Scalaire : un responsable, N contributeurs. « Assigné » et non « créateur » — sinon une tâche créée *pour* quelqu'un lui reste invisible en niveau `own`.
- `created_by_id` — informatif (audit), **aucun pouvoir** sur la visibilité.
- `e_<entity>__teams` — table satellite du partage par équipe, base du niveau `team`.

**Clés étrangères** (ADR n°13) — la position hors périmètre `e_*` de `users`/`teams` n'y fait pas obstacle, c'est vérifié :

| Clé étrangère | `ON DELETE` | Motif |
|---|---|---|
| `e_<entity>.owner_id → users.id` | `NO ACTION` | Un enregistrement sans responsable devient introuvable sans alerte (ADR n°16) |
| `e_<entity>.created_by_id → users.id` | `NO ACTION` | Aligné : aucun compte ne se supprime, il se désactive |
| `e_<entity>__teams.record_id → e_<entity>.id` | `CASCADE` | La ligne de partage n'a plus d'objet |
| `e_<entity>__teams.team_id → teams.id` | `CASCADE` | Suppression d'équipe = acte volontaire, averti en UI |

⚠️ Séquencement imposé : `doctrine:migrations:migrate` **avant** `crm:rebuild` — sans les tables cibles, le rebuild échoue en `SQLSTATE[42P01]`.

**`owner_id` vide ne veut pas dire « public »** mais « invisible » (ADR n°16). Le pool des non-attribués se sert par un vecteur d'accès explicite, jamais par la sémantique du `NULL`.

**Forme du filtre** : une **disjonction extensible de sources d'accès** — le moteur collecte N conditions (`owner_id = :me`, appartenance d'équipe, plus tard tout champ déclaré `grantsAccess`) et les assemble en `OR`. Ajouter un vecteur d'accès doit être l'ajout d'un contributeur, jamais la réécriture du filtre.

---

## 4. Architecture applicative & modularité

### 4.1 Couches (hexagonal-ish)

```
Domain          → métadonnées, entités, règles métier (zéro dépendance framework)
Application     → cas d'usage / handlers, orchestration
Infrastructure  → Doctrine, DBAL, Typesense, Mailer, filesystem, Messenger
Http            → contrôleurs, Twig, HTMX, API      (canal de livraison)
Console         → commandes CLI, ex. crm:rebuild    (canal de livraison)
```

> Convention retenue : **flat**. Les canaux de livraison `Http/` et `Console/` sont des
> frères de premier niveau (pas d'umbrella `UI`). HTTP et CLI (rebuild, workers Messenger)
> sont des pairs. En hexagonal strict, ces « driving adapters » pourraient vivre sous
> `Infrastructure` — on préfère des dossiers de présentation dédiés, plus lisibles. Règle à
> tenir dans **tous** les modules.

**Symfony Messenger** dès le départ pour l'asynchrone : indexation Typesense, envoi d'emails, exécution de workflows, notifications.

### 4.2 Modularité : concevoir les coutures, pas (encore) l'API publique

- **Le noyau se traite comme le premier module.** `Core` et module « Tourisme » utilisent les mêmes mécanismes d'enregistrement (dogfooding).
- **Manifeste de module** : chaque module déclare ses métadonnées (entités, champs, layouts), ses services, ses points d'accroche.
- **Extension par events + services tagués**, plutôt que par héritage.
- **Règle d'or** : API publique de modules exposée **seulement après** avoir écrit soi-même 2-3 modules.
- **Bundle vs pas bundle** : **une seule application Symfony** + modules comme composants namespacés + registre maison. Bundles Composer réservés à ce qui doit vivre hors du dépôt.

### 4.3 Références à étudier

- **Sylius** — GridBundle (tableaux dynamiques filtrables), ResourceBundle (CRUD), système de plugins. La référence Symfony.
- **EspoCRM** — vision produit, metadata-first, ACL, rebuild.
- **Twenty** — UX moderne.

---

## 5. Recherche & indexation (Typesense)

- Index **piloté par les métadonnées** : on déclare ce qui est indexable au niveau des définitions. Synchro via **events + Messenger** (réindexation asynchrone).
- **Frontière claire** entre requêtes SQL (listes filtrées relationnelles, ACL) et requêtes moteur de recherche (plein-texte, facettes).
- À implémenter **après** le noyau.

---

## 6. Stack front & technique

- **PHP 8.4+**, **Symfony 8.1**, **PostgreSQL**.
- **Twig + HTMX** (HTML généré serveur — idéal pour une UI pilotée par métadonnées) + **Alpine.js** (interactivité locale).
- **Tailwind CSS v4 + Iconify**.
- **Charte** : orange de marque + gris neutre très foncé. `assets/app.css` sépare *primitives*
  (échelle `brand-*`) et **tokens sémantiques** (`--surface`, `--fg`, `--primary`…), les templates
  n'employant que les rôles — un pont `@theme inline` les expose en utilitaires (`bg-surface`,
  `text-fg`) et prépare la bascule `[data-theme="dark"]`. `--primary` est fixé au cran **700**
  et non 600 : c'est le premier orange assez sombre pour porter du **blanc** à 4,5:1 (5,1:1
  contre 3,6:1 pour le 600). Contrainte mesurable, pas esthétique — l'orange y est donc profond,
  les crans clairs restant disponibles pour de l'accent non textuel.
- **Formulaires** : thème Twig maison (`templates/form/tailwind_form_layout.html.twig`) reprenant
  `tailwind_2_layout` avec les tokens à la place de ses couleurs brutes. Deux `use` **et l'ordre
  compte** — `use` n'est pas transitif pour `parent()`, introuvable sinon dans les blocs que
  `tailwind_2_layout` ne redéfinit pas (textarea, date, boutons). Couvert par un test de rendu :
  c'est la seule configuration Twig dont une erreur reste muette jusqu'au premier affichage.
- À regarder avant de tout coder à la main : **Symfony UX / Live Components** (évite de la glue Alpine sans être un framework front).
- **Dev** : `symfony serve` (PHP sur l'hôte). Docker Compose ne porte que les **services de
  support** : postgres, mailpit, typesense (plus tard). Worker Messenger sur l'hôte en dev.
- **Prod / CI** : conteneurisée (Dockerfile PHP + worker) — déploiement rapide multi-services,
  sans creuser l'écart dev/prod. Garder le PHP hôte aligné (8.4, extensions `pdo_pgsql`, `intl`…).

> ⚠️ Point de lucidité : les **builders** (constructeur de tableaux, dashboards, layouts en drag-and-drop) sont lourds **côté client** — seul endroit où le « zéro framework » coûte vraiment. À planifier comme de vrais chantiers.

---

## 7. Colonne vertébrale (ordre de construction)

Le noyau irréductible, dans l'ordre :

1. **Moteur de métadonnées** — définitions entités/champs/relations + stockage + *rebuild*.
2. **Persistance pilotée par métadonnées** — couche DBAL générique (cf. §2).
3. **Auth + modèle de permissions** — rôles / équipes / ACL record-level injectée en requête (cf. §3).
4. **Admin de définition** — créer/éditer entités et champs via l'UI.
5. **Vue liste générique (« grid ») + vue/formulaire d'enregistrement (« layout »)**.

**Tout le reste se pose dessus** : dashboards, reporting, workflows, emails (réception/envoi, signatures, modèles), notifications, documents/pièces jointes, formulaires publics, personnalisation profil (timezone, devise…), collaboration temps réel, personnalisation de la navigation.

Règle : **pas** de dashboard/table builder avant une liste générique fonctionnelle.

---

## 8. Premier *vertical slice*

Objectif : traverser **toute la stack** sur **une seule** entité définie par métadonnées, pour valider les décisions ouvertes avant de généraliser.

Entité : **`Visite guidée`** (dates, capacité, langue, tarif, + relation vers `Guide`).

Le slice livre : métadonnées de l'entité (livrées **par un module**, pas encore par l'admin) → rebuild → **table réelle** → repository DBAL → **liste filtrable** + **formulaire création/édition** en Twig/HTMX → le tout **soumis à l'ACL**. Si le parcours est propre, l'architecture tient. Sinon, on ajuste §2 **avant** de construire dessus.

---

## 9. Standards « open source crédible » (dès j1)

- **PHPStan** niveau max + **PHP-CS-Fixer** (PSR-12) en CI.
- **Tests** ciblés : moteur de métadonnées, persistance, ACL.
- **Conteneurisation** (déploiement rapide multi-services).
- **Licence** choisie en connaissance de cause (EspoCRM : GPLv3 ; Sylius : MIT). Permissive = contributeurs/modules commerciaux plus faciles ; copyleft = protège le commun. **À décider avant la première publication.**
- **CONTRIBUTING + conventions** documentées tôt.

---

## 10. Journal des décisions (ADR)

| # | Décision | Statut | Note |
|---|---|---|---|
| 1 | Persistance des entités dynamiques : DBAL metadata-repo vs Doctrine ORM généré | **Ouverte** | Trancher via le vertical slice §8 |
| 2 | Frontière « module (code) » vs « admin (runtime) » : qui crée les entités | **Décidée : les deux** | Modules + admin runtime doivent coexister (priorité/fusion/migration). **Hors du premier slice** — on démarre en module-only |
| 3 | Versionnage / migration des métadonnées entre versions de modules | **Ouverte** | À concevoir après le slice (lié à l'ADR n°2) |
| 4 | Licence du projet : **AGPLv3** + **CLA** (dual-licensing / open-core) ; copyright « Enzo Brigati » | **Décidée** | Copyleft réseau (protège même en SaaS), préserve la réversibilité (assouplir possible via CLA, l'inverse non). `LICENSE` (AGPL-3.0) + en-tête de fichier via `header_comment` (php-cs-fixer). `CONTRIBUTING.md` + CLA à rédiger **avant** d'accepter des contributions tierces |
| 5 | Nom de code du projet | **Ouverte** | — |
| 6 | Serveur applicatif de prod : **FrankenPHP** (HTTP + worker Messenger dans la même image) | **Décidée (Phase 0)** | Alternative php-fpm + nginx écartée pour la simplicité mono-image. À réévaluer avant la prod réelle |
| 7 | Emplacement des entités ORM techniques : `src/Infrastructure/Persistence/Entity` | **Décidée (Phase 0)** | Garde `Domain` sans dépendance framework — les attributs Doctrine (couplage framework) vivent en Infrastructure |
| 8 | `src/Kernel.php` exclu de l'analyse PHPStan | **Décidée (Phase 0, outillage)** | Faux positif « `getAllowedEnvs()` unused » : override d'une méthode privée de `KernelTrait`, appelée au runtime mais analysée isolément par PHPStan |
| 9 | Représentation des métadonnées : `EntityDefinition` / `FieldDefinition` (objets `Domain` immuables) = **format canonique** ; source = **code PHP** via `MetadataProvider` | **Décidée (Phase 1)** | La *description* d'une entité (produit un `EntityDefinition`) ≠ une *classe-entité* Doctrine (bannie). Source interchangeable à terme : code, puis base (admin runtime, ADR n°2) → même artefact. Table de définitions **différée** avec l'admin runtime |
| 10 | Organisation & enregistrement des modules : composants namespacés sous `src/Module/<Nom>/`, enregistrés par **autoconfiguration** Symfony ; convention **un `MetadataProvider` par module** ; **pas de bundles** | **Décidée (Phase 1)** | Confirme §4.2. Manifeste de module, registre/activation, packaging distribuable (skeleton/bundles) **différés** après 2-3 modules écrits — garde-fou : pas d'API de modules avant d'avoir senti les vrais joints |
| 11 | Matérialisation du schéma (rebuild) : **apply-direct** (diff métadonnées ↔ base via DBAL `Comparator`, appliqué à chaud) = mécanisme **cœur** ; **migrations versionnées** = couche différée pour la source *code* | **Décidée (Phase 1)** | Le cœur doit servir **les deux** sources (module ET admin-runtime, ADR n°2) : l'admin crée en prod sans Git ni déploiement → apply-direct obligatoire. `SchemaProvider` de `doctrine/migrations` vérifié **injectable** → génération de migrations possible plus tard sans se fermer de porte. Apply-direct destructif à **encadrer avant la prod** (additif par défaut, destructif confirmé) |
| 12 | `Record` (instance d'entité dynamique) = **Entity mutable** (`set()`) à identité `readonly` ; dirty-tracking par **snapshot sur l'entité** (`changes()`, comparaison `<=>` par valeur) | **Décidée (Phase 1)** | Règle **descriptions immuables / données mutables**. Snapshot-sur-entité (pas d'identity-map repository) → on n'importe pas de UnitOfWork, `update` autosuffisant et n'écrit que les colonnes modifiées + `updated_at`. Diff **pur PHP** → `Record` reste sans dépendance DBAL (Domain pur) ; la précision « représentation base » reste une passe optionnelle repository si besoin. Édition web = *reload-then-apply* (find → set → update) contre le lost-update |
| 13 | **Modèle d'ACL record-level** : `owner_id` = **responsable assigné** (scalaire) + `created_by_id` informatif + partage d'équipe par **table satellite** `e_<entity>__teams`. Abandon du `team_id` scalaire | **Décidée (Phase 1)** | `owner_id` porte l'**assignation**, pas la création : sinon une tâche créée *pour* quelqu'un lui reste invisible en niveau `own` — le cas le plus banal d'un CRM. Reste scalaire (un responsable, N contributeurs — cf. Jira/Linear/GitHub) : la co-visibilité est un besoin d'*accès*, pas de *responsabilité*. Le partage d'équipe passe d'un scalaire à une table de liaison parce que `team_id` répondait à la mauvaise question (l'équipe *responsable*, alors que l'ACL interroge la *visibilité*, non singulière par nature). **Table satellite par entité** plutôt que table polymorphe unique (`record_teams(entity_name, …)`) : une structure portée par les données au lieu du schéma est un cousin de l'EAV, banni comme colonne vertébrale (§1) ; la satellite donne de vraies FK, un `ON DELETE CASCADE` gratuit et des index par entité. Prix assumé : une requête transverse « tout ce que voit l'équipe X » coûtera N requêtes. **FK réelles vers `users`/`teams`** malgré leur position hors du périmètre `e_*`. L'argument inverse (« le `Comparator` ne les voit pas, il raisonnerait sur un schéma tronqué ») a été **vérifié faux** : une FK sortant du périmètre est générée normalement, puis reconnue comme déjà en place au rebuild suivant (« Schéma déjà synchronisé ») — `ForeignKeyConstraint` ne stocke le nom de la table cible que comme une chaîne, la cible n'a jamais besoin d'être présente dans l'objet `Schema`. Seul coût réel, également testé : la table cible doit exister au moment du rebuild (`SQLSTATE[42P01]` sinon), donc `doctrine:migrations:migrate` **avant** `crm:rebuild` — à scripter dans le `Makefile`. `ON DELETE` : **`NO ACTION`** sur `owner_id` et `created_by_id` (on ne supprime pas un compte, on le désactive — la base le fait *respecter* au lieu de l'espérer ; `SET NULL` créerait des enregistrements introuvables, cf. ADR n°16) ; **`CASCADE`** sur `record_id` (la ligne de partage n'a plus d'objet) et sur `team_id` (supprimer une équipe est un acte volontaire, averti en UI — `NO ACTION` rendrait toute équipe ayant servi indestructible, donc obligerait à inventer une désactivation d'équipe). Contrepartie tardive assumée : 50 entités créées par l'admin = 100 FK entrantes sur `users`, tout `ALTER` sur cette table devenant lourd. La satellite est aussi le socle des **champs multi-valués et relations many-to-many** de la Phase 2 — le partage d'équipe en est le premier usage, pas la raison d'être |
| 14 | **Découplage champ métier / vecteur d'accès** ; filtre ACL écrit comme **disjonction extensible de sources d'accès** | **Décidée (Phase 1)** | Un champ de type `User`/`Team` créé par l'admin (« utilisateurs en charge ») sert à afficher, filtrer, trier — **jamais** à accorder l'accès. Conséquence : quand l'ACL est `all`, un champ métier suffit à tout (« mes tâches » = un filtre) ; dès qu'elle restreint, il faut un vecteur d'accès explicite. D'où la contrainte structurante : le filtre ne doit **jamais** être écrit en dur (`owner_id = :me OR EXISTS(teams)`) mais assemblé depuis N contributeurs. C'est la seule partie non rétro-fittable ; le reste est additif. **Reportés sans dette** (tous des *ajouts*, aucune transformation) : `grantsAccess` sur un champ métier ; table système de partage par utilisateurs ; portée par défaut d'entité (*OWD* Salesforce) et son emplacement (entité vs rôle) ; `FieldType::User`/`Team` ; pont compte ↔ enregistrement métier (*portal user* Espo). Arbitrage `grantsAccess` vs table de partage laissé ouvert : à trancher avec un écran sous les yeux — argument en faveur du premier, un accès qui porte un nom s'explique et se nettoie, une ligne anonyme non |
| 15 | **Nommage des structures satellites** : `e_<entity>__<suffixe>` (double underscore) ; pattern de nom d'entité durci en `/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/` | **Décidée (Phase 1)** | Le pattern initial acceptait `visite_teams` comme nom d'entité → collision avec la satellite de `visite`. Rendre la collision **structurellement impossible** plutôt que la surveiller au rebuild : `__` interdit dans un nom d'entité, réservé au moteur (corrige au passage l'underscore terminal, accepté avant). Bénéfice secondaire : `e_visite__teams` se lit d'emblée comme satellite en `psql`, là où `e_visite_teams` est ambigu — la même ambiguïté qui causait la collision. Corollaire : `teams` rejoint `SYSTEM_COLUMNS`, sinon un champ métier homonyme réclamerait la même satellite. Convention réutilisée par les satellites à venir (`e_visite__guides`, `e_task__collaborateurs`) |
| 16 | **Sémantique fermée de `owner_id IS NULL`** : un enregistrement sans responsable n'est visible de personne (hors niveau `all`) — **jamais** « visible par tous » | **Décidée (Phase 1)** | *Fail-safe defaults* (Saltzer & Schroeder, 1975) : dans le doute, refuser l'accès. Le filtre `own` produit `owner_id = :me` ; `NULL = 12` étant *inconnu* en SQL, la ligne est exclue — comportement conservé tel quel. L'inverse (`NULL` = public) ferait de tout oubli d'`owner_id` (import CSV, appel d'API mal formé, migration bâclée) une **fuite**. Les deux modes de défaillance ne sont pas symétriques : une disparition est **signalée** (« je ne retrouve plus ma visite », connu dans l'heure), une fuite est **silencieuse** (ceux qui voient trop ne s'en aperçoivent pas, celui qui devait être protégé ne sait pas qu'il ne l'est plus) → on choisit l'échec bruyant. Second motif : la portée « visible par tout le monde » a **déjà** un emplacement prévu (portée par défaut d'entité, ADR n°14) ; deux mécanismes concurrents dont un implicite rendraient tout incident inanalysable. Le **pool de non-attribués** (file d'entrée à la Zendesk / Jira Service Desk) reste servi, mais comme *contributeur explicite* de la disjonction, activable par entité. `owner_id` **reste nullable** : une demande arrivée d'un formulaire public n'a pas de responsable naturel, et le forcer imposerait un compte technique fictif — écarté, un tel compte fuite dans chaque sélecteur d'utilisateur, chaque statistique de charge et chaque filtre. Ce cas se résout **sans mécanisme neuf** : `owner_id` vide + partage d'équipe à la création (l'équipe voit, un membre s'attribue, le pool se vide) ; il ne réclame qu'une *valeur* par défaut sur l'entité, pas un moteur de règles d'assignation à la Salesforce |
| 17 | **`User` = compte de connexion minimal**, pas fiche personne : `email` (identifiant), `password`, `firstName`, `lastName`, `isActive`, `roles` Symfony, `teams`. **`Team` plate**, `name` unique | **Décidée (Phase 1)** | Premier endroit où la **frontière de persistance frotte réellement** (§2). `User` est en Doctrine ORM, donc **hors du moteur de métadonnées** : tout champ posé dessus échappe définitivement à l'admin — ni renommable, ni masquable, ni complétable — ce qui creuse une zone morte au cœur d'un produit dont l'objectif directeur est « ne jamais être bloqué par le modèle de données ». Les données métier sur les personnes iront donc dans des **entités dynamiques** (`Collaborateur`, `Guide`) reliées au compte : *le compte n'est pas la fiche*. EspoCRM fait l'inverse (son `User` est extensible comme n'importe quelle entité) — il n'a **qu'un seul** ORM, nous en avons deux et la frontière tombe exactement ici. Prix assumé, différé et localisé : deux objets pour une personne, un pont à construire (*portal user*, ADR n°14) et une UI qui devra les présenter comme un tout. Détails : identifiant = **e-mail** (son changement déconnecte les sessions, accepté) ; `id` en `INTEGER` et non `BIGINT` alors qu'`owner_id` est `BIGINT` — Doctrine ORM mappe `BIGINT` sur `string` PHP, friction permanente pour 2 milliards de comptes qu'on n'aura jamais, et Postgres compare `bigint = integer` sans perdre l'index ; `password` **non initialisée** plutôt que nullable (colonne `NOT NULL`, mais le hachage exige l'objet `User`, donc pas de passage par le constructeur) ; entités **non `final`** contrairement au reste du projet — `ProxyFactory` génère `class <proxy> extends <className>`, une entité finale casserait le lazy loading. `Role` ACL reporté : il ne change pas la *forme* de la requête, seulement le niveau qu'on lui passe |
| 18 | **Étanchéité mutuelle des deux moteurs de schéma** : `doctrine.dbal.schema_filter: ~^(?!e_)~` côté ORM, symétrique du filtre `e_*` de `SchemaRebuilder` | **Décidée (Phase 1)** | Sans ce filtre, l'ORM ne trouvant les tables `e_*` dans aucun mapping conclut qu'elles sont de trop : `doctrine:schema:update --dump-sql` produisait **`DROP TABLE e_visite`** (vérifié) — la première migration du projet aurait détruit toutes les données métier. Chaque moteur ne voit désormais que son périmètre : migrations versionnées pour le technique (`users`, `teams`, `messenger_messages`), apply-direct pour les entités dynamiques. Corollaire opérationnel des FK de l'ADR n°13 : **`doctrine:migrations:migrate` avant `crm:rebuild`**, sinon `SQLSTATE[42P01]`. Scripté sur les trois chemins (`composer db:test`, `make db-test`, étape CI) — la base de *test* réclame la même préparation, ce que les FK ont révélé en transformant une lacune dormante (`app_test` créée à la main, jamais en CI) en panne visible |
| 19 | **`Record` sépare attributs système et valeurs métier** ; la **validation passe du repository à `EntityDefinition`** (`validate(Record)`, `validateChanges(array)`) | **Décidée (Phase 1)** — *révise l'ADR n°12* | L'ADR n°12 posait un `Record` « volontairement bête », ignorant la distinction système/métier, le repository appliquant la politique. Symptôme que la frontière était mal placée : `EntityRepository` (Infrastructure) levait `InvalidRecord` (Domain) — une couche technique portant une règle métier. La validation est donc devenue une **méthode d'instance** de la définition, seule à savoir ce qu'est un champ requis (forme statique `EntityDefinition::validate($definition, $record)` écartée : passer l'objet en argument d'une méthode de sa propre classe, c'est réécrire `$this`). Deux méthodes et non une : `validate()` exige un enregistrement **complet** (requis présents), `validateChanges()` accepte un **diff partiel** — un update ne touche que ce qu'il déclare. Côté `Record`, `values()` ne porte plus que du métier ; `id`, `createdAt`, `updatedAt`, `createdById` sont des attributs en lecture seule ; `ownerId` est le **seul système mutable** (la réassignation est une opération courante), suivi à part par `ownerChanged()` pour qu'une réassignation *seule* déclenche l'écriture. Le tri à l'hydratation se fait **par les métadonnées** (`array_intersect_key` sur `fields()`) : est métier ce que la définition déclare, système tout le reste — aucune liste de colonnes dupliquée. Bénéfice immédiat : un formulaire piloté par métadonnées affichera `values()` sans filtrer, et la validation n'a plus aucune colonne système à écarter |
| 20 | **Authentification** : formulaire e-mail/mot de passe, `src/Http/Security/`, verrouillage global, `EquatableInterface` sur `User` | **Décidée (Phase 1)** | Emplacement sous **`Http`** : un authenticator lit une requête et rend une redirection, c'est le canal de livraison — les voters et le futur filtre ACL n'y vont pas, ils ne dépendent d'aucun canal. `access_control` **verrouille tout sauf `/login`** : posé d'emblée, aucun contrôleur écrit ensuite n'a à supposer un utilisateur absent. **`EquatableInterface` est un correctif de sécurité, pas du confort** : le `user_checker` n'est consulté qu'à *l'authentification*, jamais au rechargement de session — sans lui, désactiver un compte ou lui retirer `ROLE_ADMIN` restait sans effet jusqu'à l'expiration de sa session. Découvert par un test écrit pour l'occasion, pas par relecture. `remember_me` **retiré** de ce que génère `make:auth` : cookie persistant de sept jours survivant à la fermeture du navigateur, sur un CRM à données personnelles et postes partagés — non demandé, trois lignes à remettre. Message d'échec **uniforme** pour un compte désactivé et un mot de passe erroné (énumération de comptes). Amorçage par `crm:user:create`, sans écran d'administration (ADR n°17) ; le mot de passe n'est **jamais** une option de ligne de commande (historique shell, journaux CI) — saisie masquée ou engendré en `--no-interaction` |

---

*Avancement : Phase 0 ✅. **Phase 1 en cours** — métadonnées `Domain` ✅, collecte par module ✅, rebuild (`SchemaFactory` + `SchemaRebuilder` + commande `crm:rebuild` : apply-direct, dry-run, garde-fou destructif) ✅, repository DBAL metadata-driven — `find` / `insert` / `update` avec `Record` typé et dirty-tracking ✅, modèle d'ACL conçu (ADR n°13-16) ✅, `User` / `Team` (ORM) + migration technique + colonnes système `owner_id`/`created_by_id` avec leurs FK ✅ (ADR n°17-18), authentification complète — formulaire, verrouillage global, révocation de session, `crm:user:create` ✅ (ADR n°20), `Record` système/métier + validation en `Domain` ✅ (ADR n°19), charte et thème de formulaire ✅.*

*__Prochaine étape :__ `CurrentActor` — abstraction de l'utilisateur courant sur le modèle de `ClockInterface` déjà injecté, pour qu'`insert()` renseigne `owner_id`/`created_by_id` (aujourd'hui laissés nuls, donc invisibles dès que le filtre existera). Puis `list` (filtres, tri) avec le filtre ACL en disjonction extensible et la satellite `e_<entity>__teams` — qui emportera le `team_id` scalaire encore en place et imposera le nommage `__` et le pattern durci (ADR n°15). Enfin le layout (sidebar dérivée du registre d'entités) et le vertical slice UI (Phase 2).*
