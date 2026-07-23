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

---

*Avancement : Phase 0 ✅. **Phase 1 en cours** — métadonnées `Domain` ✅, collecte par module ✅, rebuild (`SchemaFactory` + `SchemaRebuilder` + commande `crm:rebuild` : apply-direct, dry-run, garde-fou destructif) ✅, repository DBAL metadata-driven — `find` / `insert` / `update` avec `Record` typé et dirty-tracking ✅. **Prochaine étape : `list` (filtres, tri) + le hook ACL dans la requête**, puis le vertical slice UI (Phase 2).*
