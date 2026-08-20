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
| 9 | Représentation des métadonnées : `EntityDefinition` / `FieldDefinition` (objets `Domain` immuables) = **format canonique** ; source = **code PHP** via `MetadataProviderInterface` | **Décidée (Phase 1)** | La *description* d'une entité (produit un `EntityDefinition`) ≠ une *classe-entité* Doctrine (bannie). Source interchangeable à terme : code, puis base (admin runtime, ADR n°2) → même artefact. Table de définitions **différée** avec l'admin runtime |
| 10 | Organisation & enregistrement des modules : composants namespacés sous `src/Module/<Nom>/`, enregistrés par **autoconfiguration** Symfony ; convention **un `MetadataProviderInterface` par module** ; **pas de bundles** | **Remplacée par l'ADR n°24** | Confirme §4.2. Manifeste de module, registre/activation, packaging distribuable (skeleton/bundles) **différés** après 2-3 modules écrits — garde-fou : pas d'API de modules avant d'avoir senti les vrais joints |
| 11 | Matérialisation du schéma (rebuild) : **apply-direct** (diff métadonnées ↔ base via DBAL `Comparator`, appliqué à chaud) = mécanisme **cœur** ; **migrations versionnées** = couche différée pour la source *code* | **Décidée (Phase 1)** | Le cœur doit servir **les deux** sources (module ET admin-runtime, ADR n°2) : l'admin crée en prod sans Git ni déploiement → apply-direct obligatoire. `SchemaProvider` de `doctrine/migrations` vérifié **injectable** → génération de migrations possible plus tard sans se fermer de porte. Apply-direct destructif à **encadrer avant la prod** (additif par défaut, destructif confirmé) |
| 12 | `Record` (instance d'entité dynamique) = **Entity mutable** (`set()`) à identité `readonly` ; dirty-tracking par **snapshot sur l'entité** (`changes()`, comparaison `<=>` par valeur) | **Décidée (Phase 1)** | Règle **descriptions immuables / données mutables**. Snapshot-sur-entité (pas d'identity-map repository) → on n'importe pas de UnitOfWork, `update` autosuffisant et n'écrit que les colonnes modifiées + `updated_at`. Diff **pur PHP** → `Record` reste sans dépendance DBAL (Domain pur) ; la précision « représentation base » reste une passe optionnelle repository si besoin. Édition web = *reload-then-apply* (find → set → update) contre le lost-update |
| 13 | **Modèle d'ACL record-level** : `owner_id` = **responsable assigné** (scalaire) + `created_by_id` informatif + partage d'équipe par **table satellite** `e_<entity>__teams`. Abandon du `team_id` scalaire | **Décidée (Phase 1)** | `owner_id` porte l'**assignation**, pas la création : sinon une tâche créée *pour* quelqu'un lui reste invisible en niveau `own` — le cas le plus banal d'un CRM. Reste scalaire (un responsable, N contributeurs — cf. Jira/Linear/GitHub) : la co-visibilité est un besoin d'*accès*, pas de *responsabilité*. Le partage d'équipe passe d'un scalaire à une table de liaison parce que `team_id` répondait à la mauvaise question (l'équipe *responsable*, alors que l'ACL interroge la *visibilité*, non singulière par nature). **Table satellite par entité** plutôt que table polymorphe unique (`record_teams(entity_name, …)`) : une structure portée par les données au lieu du schéma est un cousin de l'EAV, banni comme colonne vertébrale (§1) ; la satellite donne de vraies FK, un `ON DELETE CASCADE` gratuit et des index par entité. Prix assumé : une requête transverse « tout ce que voit l'équipe X » coûtera N requêtes. **FK réelles vers `users`/`teams`** malgré leur position hors du périmètre `e_*`. L'argument inverse (« le `Comparator` ne les voit pas, il raisonnerait sur un schéma tronqué ») a été **vérifié faux** : une FK sortant du périmètre est générée normalement, puis reconnue comme déjà en place au rebuild suivant (« Schéma déjà synchronisé ») — `ForeignKeyConstraint` ne stocke le nom de la table cible que comme une chaîne, la cible n'a jamais besoin d'être présente dans l'objet `Schema`. Seul coût réel, également testé : la table cible doit exister au moment du rebuild (`SQLSTATE[42P01]` sinon), donc `doctrine:migrations:migrate` **avant** `crm:rebuild` — à scripter dans le `Makefile`. `ON DELETE` : **`NO ACTION`** sur `owner_id` et `created_by_id` (on ne supprime pas un compte, on le désactive — la base le fait *respecter* au lieu de l'espérer ; `SET NULL` créerait des enregistrements introuvables, cf. ADR n°16) ; **`CASCADE`** sur `record_id` (la ligne de partage n'a plus d'objet) et sur `team_id` (supprimer une équipe est un acte volontaire, averti en UI — `NO ACTION` rendrait toute équipe ayant servi indestructible, donc obligerait à inventer une désactivation d'équipe). Contrepartie tardive assumée : 50 entités créées par l'admin = 100 FK entrantes sur `users`, tout `ALTER` sur cette table devenant lourd. La satellite est aussi le socle des **champs multi-valués et relations many-to-many** de la Phase 2 — le partage d'équipe en est le premier usage, pas la raison d'être |
| 14 | **Découplage champ métier / vecteur d'accès** ; filtre ACL écrit comme **disjonction extensible de sources d'accès** | **Décidée (Phase 1)** | Un champ de type `User`/`Team` créé par l'admin (« utilisateurs en charge ») sert à afficher, filtrer, trier — **jamais** à accorder l'accès. Conséquence : quand l'ACL est `all`, un champ métier suffit à tout (« mes tâches » = un filtre) ; dès qu'elle restreint, il faut un vecteur d'accès explicite. D'où la contrainte structurante : le filtre ne doit **jamais** être écrit en dur (`owner_id = :me OR EXISTS(teams)`) mais assemblé depuis N contributeurs. C'est la seule partie non rétro-fittable ; le reste est additif. **Reportés sans dette** (tous des *ajouts*, aucune transformation) : `grantsAccess` sur un champ métier ; table système de partage par utilisateurs ; portée par défaut d'entité (*OWD* Salesforce) et son emplacement (entité vs rôle) ; `FieldType::User`/`Team` ; pont compte ↔ enregistrement métier (*portal user* Espo). Arbitrage `grantsAccess` vs table de partage laissé ouvert : à trancher avec un écran sous les yeux — argument en faveur du premier, un accès qui porte un nom s'explique et se nettoie, une ligne anonyme non |
| 15 | **Nommage des structures satellites** : `e_<entity>__<suffixe>` (double underscore) ; pattern de nom d'entité durci en `/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/` | **Décidée (Phase 1)** | Le pattern initial acceptait `visite_teams` comme nom d'entité → collision avec la satellite de `visite`. Rendre la collision **structurellement impossible** plutôt que la surveiller au rebuild : `__` interdit dans un nom d'entité, réservé au moteur (corrige au passage l'underscore terminal, accepté avant). Bénéfice secondaire : `e_visite__teams` se lit d'emblée comme satellite en `psql`, là où `e_visite_teams` est ambigu — la même ambiguïté qui causait la collision. Corollaire : `teams` rejoint `SYSTEM_COLUMNS`, sinon un champ métier homonyme réclamerait la même satellite. Convention réutilisée par les satellites à venir (`e_visite__guides`, `e_task__collaborateurs`) |
| 16 | **Sémantique fermée de `owner_id IS NULL`** : un enregistrement sans responsable n'est visible de personne (hors niveau `all`) — **jamais** « visible par tous » | **Décidée (Phase 1)** | *Fail-safe defaults* (Saltzer & Schroeder, 1975) : dans le doute, refuser l'accès. Le filtre `own` produit `owner_id = :me` ; `NULL = 12` étant *inconnu* en SQL, la ligne est exclue — comportement conservé tel quel. L'inverse (`NULL` = public) ferait de tout oubli d'`owner_id` (import CSV, appel d'API mal formé, migration bâclée) une **fuite**. Les deux modes de défaillance ne sont pas symétriques : une disparition est **signalée** (« je ne retrouve plus ma visite », connu dans l'heure), une fuite est **silencieuse** (ceux qui voient trop ne s'en aperçoivent pas, celui qui devait être protégé ne sait pas qu'il ne l'est plus) → on choisit l'échec bruyant. Second motif : la portée « visible par tout le monde » a **déjà** un emplacement prévu (portée par défaut d'entité, ADR n°14) ; deux mécanismes concurrents dont un implicite rendraient tout incident inanalysable. Le **pool de non-attribués** (file d'entrée à la Zendesk / Jira Service Desk) reste servi, mais comme *contributeur explicite* de la disjonction, activable par entité. `owner_id` **reste nullable** : une demande arrivée d'un formulaire public n'a pas de responsable naturel, et le forcer imposerait un compte technique fictif — écarté, un tel compte fuite dans chaque sélecteur d'utilisateur, chaque statistique de charge et chaque filtre. Ce cas se résout **sans mécanisme neuf** : `owner_id` vide + partage d'équipe à la création (l'équipe voit, un membre s'attribue, le pool se vide) ; il ne réclame qu'une *valeur* par défaut sur l'entité, pas un moteur de règles d'assignation à la Salesforce |
| 17 | **`User` = compte de connexion minimal**, pas fiche personne : `email` (identifiant), `password`, `firstName`, `lastName`, `isActive`, `roles` Symfony, `teams`. **`Team` plate**, `name` unique | **Décidée (Phase 1)** | Premier endroit où la **frontière de persistance frotte réellement** (§2). `User` est en Doctrine ORM, donc **hors du moteur de métadonnées** : tout champ posé dessus échappe définitivement à l'admin — ni renommable, ni masquable, ni complétable — ce qui creuse une zone morte au cœur d'un produit dont l'objectif directeur est « ne jamais être bloqué par le modèle de données ». Les données métier sur les personnes iront donc dans des **entités dynamiques** (`Collaborateur`, `Guide`) reliées au compte : *le compte n'est pas la fiche*. EspoCRM fait l'inverse (son `User` est extensible comme n'importe quelle entité) — il n'a **qu'un seul** ORM, nous en avons deux et la frontière tombe exactement ici. Prix assumé, différé et localisé : deux objets pour une personne, un pont à construire (*portal user*, ADR n°14) et une UI qui devra les présenter comme un tout. Détails : identifiant = **e-mail** (son changement déconnecte les sessions, accepté) ; `id` en `INTEGER` et non `BIGINT` alors qu'`owner_id` est `BIGINT` — Doctrine ORM mappe `BIGINT` sur `string` PHP, friction permanente pour 2 milliards de comptes qu'on n'aura jamais, et Postgres compare `bigint = integer` sans perdre l'index ; `password` **non initialisée** plutôt que nullable (colonne `NOT NULL`, mais le hachage exige l'objet `User`, donc pas de passage par le constructeur) ; entités **non `final`** contrairement au reste du projet — `ProxyFactory` génère `class <proxy> extends <className>`, une entité finale casserait le lazy loading. `Role` ACL reporté : il ne change pas la *forme* de la requête, seulement le niveau qu'on lui passe |
| 18 | **Étanchéité mutuelle des deux moteurs de schéma** : `doctrine.dbal.schema_filter: ~^(?!e_)~` côté ORM, symétrique du filtre `e_*` de `SchemaRebuilder` | **Décidée (Phase 1)** | Sans ce filtre, l'ORM ne trouvant les tables `e_*` dans aucun mapping conclut qu'elles sont de trop : `doctrine:schema:update --dump-sql` produisait **`DROP TABLE e_visite`** (vérifié) — la première migration du projet aurait détruit toutes les données métier. Chaque moteur ne voit désormais que son périmètre : migrations versionnées pour le technique (`users`, `teams`, `messenger_messages`), apply-direct pour les entités dynamiques. Corollaire opérationnel des FK de l'ADR n°13 : **`doctrine:migrations:migrate` avant `crm:rebuild`**, sinon `SQLSTATE[42P01]`. Scripté sur les trois chemins (`composer db:test`, `make db-test`, étape CI) — la base de *test* réclame la même préparation, ce que les FK ont révélé en transformant une lacune dormante (`app_test` créée à la main, jamais en CI) en panne visible |
| 19 | **`Record` sépare attributs système et valeurs métier** ; la **validation quitte le repository pour le `Domain`**, portée par l'**objet validé** : `Record::validateAgainst()` / `validateChangesAgainst()`, `RecordQuery::validateAgainst()` | **Décidée (Phase 1)** — *révise l'ADR n°12, révisée le 2026-08-12* | L'ADR n°12 posait un `Record` « volontairement bête », le repository appliquant la politique. Symptôme que la frontière était mal placée : `EntityRepository` (Infrastructure) levait `InvalidRecord` (Domain) — une couche technique portant une règle métier. **Première correction** : la validation devient une méthode de `EntityDefinition`, seule à savoir ce qu'est un champ requis. **Correction suivante, celle qui tient** : c'est l'**objet douteux** qui prouve sa conformité au référentiel, jamais le référentiel qui valide ses visiteurs. Déclencheur : `validateQuery(RecordQuery)` ajoutée pour les listes a fait apparaître le défaut de forme — `EntityDefinition` comptait alors **deux accesseurs pour trois méthodes de validation**, et `Domain\Metadata` importait `Domain\Query`, le référentiel dépendant du cas d'usage. Projeté sur la suite (formulaire, import CSV, API, export), chacun aurait ajouté sa méthode : la classe qui *décrit* une entité aurait grossi au rythme de ses **clients**. La règle retenue s'énonce en une phrase et vaut partout, au lieu d'une frontière à réexpliquer à chaque cas. Effets vérifiés : `EntityDefinition` retombe à un descripteur pur (nom, `fields()`, `field()`), le cycle entre les deux espaces de noms disparaît, `InvalidQuery` rejoint `Domain\Query\Exception`, et **trois tests quittent l'intégration pour l'unitaire** — ils bootaient un kernel et rebâtissaient une table Postgres pour observer une boucle `foreach`. La garde reste sur le **chemin obligatoire** : c'est `list()` / `insert()` / `update()` qui appellent, aucun appelant ne peut l'oublier. Alternative écartée — laisser le repository boucler sur `field()` : défendable (la protection au contact de la concaténation SQL, rien ajouté à l'API du `Domain`), mais elle condamnait ces tests à traverser toute la pile et ne disait toujours pas *à qui* la validation appartient. Détails inchangés : `values()` ne porte que du métier ; `id`, `createdAt`, `updatedAt`, `createdById` en lecture seule ; `ownerId` seul système mutable, suivi par `ownerChanged()` ; tri à l'hydratation par `array_intersect_key` sur `fields()` — est métier ce que la définition déclare, système tout le reste ; deux méthodes et non un drapeau, « complet » et « partiel » étant deux contrats |
| 20 | **Authentification** : formulaire e-mail/mot de passe, `src/Http/Security/`, verrouillage global, `EquatableInterface` sur `User` | **Décidée (Phase 1)** | Emplacement sous **`Http`** : un authenticator lit une requête et rend une redirection, c'est le canal de livraison — les voters et le futur filtre ACL n'y vont pas, ils ne dépendent d'aucun canal. `access_control` **verrouille tout sauf `/login`** : posé d'emblée, aucun contrôleur écrit ensuite n'a à supposer un utilisateur absent. **`EquatableInterface` est un correctif de sécurité, pas du confort** : le `user_checker` n'est consulté qu'à *l'authentification*, jamais au rechargement de session — sans lui, désactiver un compte ou lui retirer `ROLE_ADMIN` restait sans effet jusqu'à l'expiration de sa session. Découvert par un test écrit pour l'occasion, pas par relecture. `remember_me` **retiré** de ce que génère `make:auth` : cookie persistant de sept jours survivant à la fermeture du navigateur, sur un CRM à données personnelles et postes partagés — non demandé, trois lignes à remettre. Message d'échec **uniforme** pour un compte désactivé et un mot de passe erroné (énumération de comptes). Amorçage par `crm:user:create`, sans écran d'administration (ADR n°17) ; le mot de passe n'est **jamais** une option de ligne de commande (historique shell, journaux CI) — saisie masquée ou engendré en `--no-interaction` |
| 21 | **`CurrentActor`** (`Infrastructure\Security`) : **classe concrète**, pas d'interface, seul endroit qui traduit « jeton Symfony → identifiant ». `insert()` y prend `created_by_id` — **jamais** `owner_id` | **Décidée (Phase 1)** | **L'argument de pureté de couche ne s'applique pas** et a été écarté : `EntityRepository` vit en `Infrastructure`, il injecte déjà `Connection` — lui interdire `Security` *par principe* serait incohérent, seul le `Domain` porte l'interdit framework. Le motif réel est ailleurs : `Security::getUser()` rend `?UserInterface`, qui n'a pas de `getId()` ; obtenir l'entier impose un `instanceof User` — donc de faire entrer l'entité **ORM** dans le code **DBAL** des entités dynamiques, c'est-à-dire de franchir la frontière de persistance (§2) au milieu du code que l'ADR n°1 doit précisément juger. Ce `instanceof` se dupliquerait ensuite chez chaque appelant (le filtre ACL de `list`, qui réclamera en plus les équipes). **Classe concrète et non interface** : une seule source d'acteur existe, une interface serait spéculative. Elle reste `final` *et* substituable en test — on ne remplace pas `CurrentActor`, on lui passe un `Security` stubbé (vérifié non finale). L'extraction se paiera avec la **seconde source** (un handler Messenger n'a pas de jeton de pare-feu et devra porter son acteur dans le message) : refactor mécanique, décision réversible. Rend **`null` hors contexte authentifié** (CLI, worker, fixtures) : `created_by_id` vide se lit « le système » — pas de compte technique fictif, il fuiterait dans chaque sélecteur d'utilisateur et chaque statistique (même motif qu'en ADR n°16). **Partage des rôles entre les deux colonnes d'utilisateur** : `created_by_id` est de l'**audit**, l'appelant ne peut pas le dicter → le repository le pose ; `owner_id` est une **assignation métier** → décision de la couche appelante (formulaire pré-rempli, plus tard valeur par défaut d'entité, ADR n°16), le repository ne lui substitue **jamais** l'acteur courant, ce serait rejouer l'équation créateur = assigné rejetée par l'ADR n°13. Prix assumé : un appelant qui oublie crée un enregistrement invisible — mode de défaillance **bruyant**, préféré à une réattribution silencieuse. Test par **jeton réel posé hors requête HTTP** (`TokenStorage::setToken`) plutôt que par service substitué : le vrai câblage est exercé. Réserve vérifiée, sans effet aujourd'hui (`switch_user` non activé) : `SwitchUserToken` porte l'usurpé comme utilisateur et l'usurpateur dans `getOriginalToken()` — le jour où l'impersonation existera, il faudra décider lequel des deux l'audit retient |
| 22 | **API de liste** : `RecordQuery` / `Filter` / `Sort` (objets immuables de `Domain`) + `RecordPage` ; noms de champs validés par `EntityDefinition` ; filtre ACL en **disjonction extensible** de contributeurs tagués, **fail-safe** | **Décidée (Phase 1)** | **Objet plutôt que tableaux** : c'est cette structure qu'un contrôleur remplira depuis une requête HTTP, et `array<string, mixed>` ne garantit au niveau max ni le nom des champs, ni le type des valeurs, ni la validité d'un sens de tri — sans compter que chaque opérateur ajouté déformerait la convention (`['date' => ['>=', $x]]`). **Quatre opérateurs** seulement (`=`, `<>`, `>=`, `<=`), le besoin réel ; leur traduction SQL vit en `Infrastructure`, le `Domain` ne connaissant aucune base. **La validation des noms de champs est une mesure de sécurité, pas de confort** : une *valeur* part en paramètre lié et ne peut rien injecter, un *nom de colonne* est concaténé dans le SQL faute de pouvoir être lié — et ces noms viendront d'une URL (colonne de tri cliquée). Portée par la requête elle-même, comme le reste de la validation (ADR n°19) ; limitée aux champs **métier**, trier sur `created_at` demandera une liste blanche explicite. **`id` clôt toujours le tri** : sans critère départageant les ex æquo, Postgres ne garantit aucun ordre et une même ligne peut apparaître page 1 puis manquer page 2 — invisible sur trois lignes de test, systématique en production. **Total par `COUNT` séparé**, soumis aux mêmes conditions *et* au même filtre d'accès : compter ce qu'on n'a pas le droit de voir en divulguerait l'existence. Côté ACL, `AccessFilter` assemble en `OR` des `AccessConstraint` tagués (`crm.access_constraint`), chacun recevant un **préfixe de paramètre** — deux sources peuvent nommer leur paramètre « me » sans se connaître. `list()` emploie des paramètres **nommés** là où `find`/`insert`/`update` restent positionnels : le mélange est interdit dans une *même* requête, pas entre requêtes distinctes, et composer des fragments par position serait ingérable. **Fail-safe** (ADR n°16) : aucune source applicable → `FALSE`, donc aucune ligne. L'ouverture actuelle est donc *déclarée* par un contributeur `UnrestrictedAccess` transitoire — une ligne qu'on lit, qu'on cherche et qu'on supprimera avec l'arrivée du `Role`, au lieu d'un régime ouvert obtenu par omission, où tout contributeur mal enregistré deviendrait une fuite silencieuse. Réserve documentée : sur un `Record` **projeté**, `has()` rend `false` pour un champ non chargé, ce qui ne veut pas dire « absent en base » ; pas d'état « partiel » ajouté au `Record` tant qu'aucun bug ne le réclame |
| 23 | **Écran de liste** : contrôleur **unique** `/e/{entity}` piloté par métadonnées ; l'état (tri, page) vit dans l'**URL** ; HTMX ne remplace que le fragment de tableau, servi par le **même** contrôleur | **Décidée (Phase 2)** | **Un seul contrôleur pour toutes les entités** : il n'y a rien de spécifique à écrire, colonnes, types et tris venant des métadonnées — un contrôleur par entité serait du code recopié décrivant ce qui est déjà décrit ailleurs. Ce n'est pas « le méta-système avant le slice » que le kickoff interdit : c'est le slice lui-même, sur une entité réelle. **État dans l'URL et non en session** : une liste triée se partage par copier-coller, se recharge, revient par le bouton Précédent — trois propriétés qu'un état serveur détruit, et que `hx-push-url` préserve malgré le remplacement partiel. **Un seul contrôleur pour les deux rendus** (page complète / fragment), distingués par l'en-tête `HX-Request` : dupliquer aurait signifié dupliquer la préparation des données, et les liens portant `href` **et** `hx-get`, l'écran continue de fonctionner sans JavaScript. Codes d'erreur : entité inconnue → **404**, champ de tri inconnu → **400** — ce dernier ne peut venir que d'une URL forgée, l'application ne produisant que des noms valides ; c'est `RecordQuery::validateAgainst()` qui l'arrête avant le SQL (ADR n°19, n°22). Le **composant `record_table`** ne connaît aucune entité et embarque sa pagination : c'est lui que HTMX remplace, une pagination restée dehors serait figée sur l'état précédent. Formatage par type dans une macro Twig (date, booléen, `money` en **centimes** — jamais de flottant sur de l'argent) : seul endroit qui traduit une donnée en texte. Colonnes = **tous** les champs déclarés, dans l'ordre de la définition ; une métadonnée de vue (choix, ordre, largeur des colonnes) est une généralisation différée jusqu'à un besoin réel. Corollaire : `EntityRepository` repasse **privé**, un contrôleur l'injectant désormais. Note d'outillage payée au prix fort : un test fonctionnel qui enchaîne deux requêtes sous transaction **doit** appeler `disableReboot()` — sinon le client redémarre le kernel, ouvre une connexion neuve, et la table comme le compte connecté (non validés) disparaissent, la seconde requête repartant en 302 vers `/login`. **Filtres délibérément absents** de ce lot : une première tentative a été retirée, l'écriture (formulaire) devant être traversée avant que la lecture soit raffinée — et parce qu'une fabrique construisant le `RecordQuery` entier depuis la requête HTTP privait le contrôleur de tout choix (projection, limite). Quand ils reviendront, la traduction devra rendre des **filtres**, le contrôleur gardant l'assemblage |
| 24 | **Libellés hors métadonnées** : clés de traduction **dérivées** (jamais saisies), catalogue `metadata` livré par le module ; **tout module est un bundle Symfony**, développé dans l'atelier `packages/` (`type: path` + symlink) | **Décidée (Phase 2)** | Symptôme : la liste affichait `capacite` en en-tête. Deux problèmes s'y confondent — le libellé d'un **champ** et celui d'un **enregistrement** (le « name field » d'EspoCRM, le *Record Name* de Salesforce) ; **seul le premier est traité ici**, le second attend la vue détail et les relations, et bute sur le fait qu'aucun champ seul ne nomme une visite (`date` + `langue`). **Le libellé ne vit pas dans `FieldDefinition`** : Espo (`entityDefs` / `i18n`), Suite (`vardefs` / `language`) et Salesforce séparent tous structure et libellé ; seul Twenty les fusionne, et il n'est pas multilingue. Motif décisif : si le libellé **est** la clé, le renommer orpheline les autres locales — rédhibitoire dès que l'admin édite en prod. **Clé dérivée et non saisie** : `visite.label` est intégralement dérivable de `EntityDefinition::$name`. Une clé saisie peut diverger d'un renommage, collisionner, rester vide — et surtout obligerait l'admin à inventer un identifiant. Espo n'en stocke aucune ; SuiteCRM en stocke une (`vname`) mais **ModuleBuilder la dérive** (`LBL_` + nom en majuscules) quand elle manque : la clé explicite n'est un choix que pour le développeur. Seule perte, la mutualisation volontaire d'une clé entre entités — rattrapable par un `translationKey` optionnel surchargeant la convention. **Préfixe, pas clé** : `.label`, `.label_plural`, et demain `.help`, `.placeholder`, les libellés d'options d'un enum se suffixent au même préfixe, sans ajouter un attribut aux métadonnées par attribut traduisible. Corollaire : `FieldDefinition` reste **inchangée** (structure pure), `EntityDefinition` ne gagne que la dérivation. **Repli obligatoire** : `trans()` n'accepte pas de valeur par défaut (vérifié) et rend l'identifiant tel quel — sans repli l'écran afficherait « visite.field.tarif.label ». D'où `MetadataTranslator`, qui interroge le catalogue avant de traduire (`has()` et non `defines()` : une clé servie par la locale de repli compte comme présente). **Défaut connu et sa parade** : rien ne garantit la complétude du catalogue — un champ ajouté sans sa ligne s'affiche sous son nom technique, sans erreur (le reproche classique fait à EspoCRM). `crm:rebuild` liste les clés manquantes, **avant** toute sortie anticipée (un schéma déjà synchronisé n'exempte pas les libellés) et **sans bloquer** : un libellé absent dégrade l'affichage, il ne corrompt rien. **Tout module est un bundle** : c'est le mécanisme par lequel Symfony découvre `translations/` et `templates/` **sans que le noyau nomme le module** (`FrameworkExtension` et `TwigExtension` testent `<bundle>/translations` et `<bundle>/templates`). Un `ModuleRegistry` maison aurait été précisément l'API prématurée que le kickoff interdit — le bundle est un contrat **déjà existant**, pas un contrat à stabiliser. `AbstractBundle` rend le coût dérisoire : une classe vide, `getPath()` remontant de deux crans jusqu'à la racine du package. **Tags posés au niveau du conteneur** (`Kernel::build()` + `registerForAutoconfiguration()`) et non par `_instanceof` : ce dernier ne couvre que les services du fichier qui le déclare, donc jamais ceux d'un bundle de module. **Le module porte son propre `config/services.yaml`**, importé depuis `loadExtension()` — `AbstractBundle` n'en charge aucun d'office (`BundleExtension::load()` n'appelle que `loadExtension()`). Miroir exact du fichier du noyau, autodécouverte (`resource: '../src/'`) et non énumération service par service : un module s'enregistre **comme** le Core, sinon le dogfooding se perd dès que le module grossit. **Atelier `packages/`** : poste de travail, pas architecture — le bundle en sortira vers son propre dépôt, le `composer.json` passant de `path` à `vcs` sans changement de code. Vérifié : `Bundle::getPath()` résout le symlink, la découverte des ressources est identique symlinkée ou installée. **Ce que `packages/` ne fait pas** : Composer n'isole rien — les 117 namespaces du projet vivent dans un autoloader unique. Il rend la dépendance *déclarable*, pas *effective* ; l'isolation réelle demandera un outil (deptrac ou règle PHPStan). En l'état `inuit/tourism` dépend de `App\Domain\Metadata` **sans pouvoir le déclarer**, le noyau n'étant pas un package : dette assumée, à payer quand le Core deviendra un bundle. **Core = couche d'assemblage, pas moteur** (lecture retenue) : `Sylius\Bundle\CoreBundle` n'est pas le socle technique mais le module qui fait tenir les autres ensemble ; le moteur reste l'application, `CoreBundle` naîtra avec sa première entité. **Cadre multi-office** : chaque office aura son dépôt forké du skeleton (modèle Sylius/Sulu — produit en `vendor/`, skeleton propriété du client et jamais mis à jour). Conséquence : les métadonnées d'un module deviennent une **API publique avec des données derrière** — renommer un champ en v2 fera voir au rebuild d'un client un DROP + ADD. Le déclencheur du « pas d'API publique avant 2-3 modules » n'est donc pas le deuxième **module** mais le deuxième **office**, et trois décisions ouvertes remontent : fusion module/admin, versionnage des métadonnées, et **table de traductions en base** (un office dira « Sortie accompagnée » là où le module dit « Visite guidée »). Le filesystem inscriptible d'Espo/Suite — l'admin écrit dans `custom/` — est **écarté** : un déploiement cesserait d'être décrit par un commit, et deux instances du même tag divergeraient. Prix reconnu : on perd le diff, la revue et le rollback des customisations, et il faudra un export métadonnées → YAML pour promouvoir en module une customisation faite en prod. `default_locale` passe de `en` à **`fr`** : l'UI est française, un catalogue `fr` n'aurait jamais été chargé |

---

*Avancement : Phase 0 ✅. **Phase 1 en cours** — métadonnées `Domain` ✅, collecte par module ✅, rebuild (`SchemaFactory` + `SchemaRebuilder` + commande `crm:rebuild` : apply-direct, dry-run, garde-fou destructif) ✅, repository DBAL metadata-driven — `find` / `insert` / `update` avec `Record` typé et dirty-tracking ✅, modèle d'ACL conçu (ADR n°13-16) ✅, `User` / `Team` (ORM) + migration technique + colonnes système `owner_id`/`created_by_id` avec leurs FK ✅ (ADR n°17-18), authentification complète — formulaire, verrouillage global, révocation de session, `crm:user:create` ✅ (ADR n°20), `Record` système/métier + validation en `Domain` ✅ (ADR n°19), charte et thème de formulaire ✅, `CurrentActor` — `insert()` estampille le créateur, l'assignation reste à l'appelant ✅ (ADR n°21), `list()` — filtres, tri, projection, pagination et point d'insertion ACL en disjonction fail-safe ✅ (ADR n°22). **Phase 2 amorcée** — écran de liste `/e/{entity}` : contrôleur générique, composant `record_table` réutilisable, tri et pagination en HTMX avec l'état dans l'URL ✅ (ADR n°23), **libellés et traductions** — clés dérivées, catalogue `metadata` livré par le module, repli sur le nom technique, contrôle des clés manquantes dans `crm:rebuild` ✅, **modularisation** — le module Tourisme devient le bundle `inuit/tourism` dans l'atelier `packages/`, tags posés par le conteneur ✅ (ADR n°24). La stack est traversée en **lecture** de bout en bout, et plus rien n'affiche un nom technique à l'écran.*

*__Prochaine étape :__ le **formulaire de création/édition** piloté par métadonnées — dernière branche non traversée du critère de sortie de la Phase 2, et la seule qui éprouve l'**écriture** (validation, erreurs, aller-retour) là où la liste n'éprouve que la lecture. Puis les filtres, et les vrais contributeurs d'accès (`own`, puis `team` avec la satellite `e_<entity>__teams`, qui emportera le `team_id` scalaire et imposera le nommage `__` et le pattern durci de l'ADR n°15), et le formulaire piloté par métadonnées (Phase 2).*


*__Points en suspens (mineurs, non tranchés) :__ (1) `InvalidRecord` vit encore dans `Domain\Metadata\Exception` alors que plus personne dans `Metadata` ne la lève — la cohérence de l'ADR n°19 voudrait `Domain\Exception`, churn d'imports sur cinq fichiers, gain de rangement seul. (2) `phpstan.dist.neon` ne fixe pas `phpVersion` : l'analyse locale tourne sur le PHP de l'hôte (8.5) alors que CI et Dockerfile ciblent **8.4** — écart silencieux, une ligne à ajouter. (3) **Aucun outil ne vérifie l'isolation des modules** : `inuit/tourism` peut taper n'importe où dans `App\` sans que rien ne bronche (ADR n°24) — deptrac ou une règle PHPStan, à poser avant que le couplage s'installe, pas après.*
