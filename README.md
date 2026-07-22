# CRM maison

Plateforme CRM **metadata-first**, modulable et pilotable via l'admin, extensible par modules
de code, sur base Symfony. Première instance métier : office de tourisme.

> Principe directeur : **flexibilité** — ne jamais être bloqué par le modèle de données.
> Voir [`CLAUDE.md`](CLAUDE.md), [`docs/architecture.md`](docs/architecture.md) et
> [`docs/kickoff.md`](docs/kickoff.md).

## Stack

- **PHP 8.4+**, **Symfony 8.1**, **PostgreSQL**
- **Doctrine DBAL + ORM** (frontière de persistance : ORM pour le technique, DBAL piloté par
  métadonnées pour les entités métier dynamiques)
- **Symfony Messenger** (asynchrone)
- Front : **Twig + HTMX + Alpine.js**, **Tailwind CSS v4**, **Iconify** — build via **Vite** (Bun)
- Dev : `symfony serve` (PHP sur l'hôte) + Docker Compose pour les services de support
- Prod / CI : conteneurisée (**FrankenPHP** + worker Messenger)

## Prérequis (dev)

- PHP **8.4+** avec extensions `pdo_pgsql`, `intl`, `ctype`, `iconv`
- [Composer](https://getcomposer.org/)
- [Symfony CLI](https://symfony.com/download)
- [Bun](https://bun.sh/) (build front)
- Docker (services de support)

## Démarrage (dev)

> Raccourcis équivalents via **Make** — `make help` liste les cibles
> (`make up`, `make install`, `make serve`, `make worker`, `make qa`, …).

```bash
# 1. Services de support (postgres + mailpit)
docker compose up -d

# 2. Dépendances
composer install
bun install

# 3. Base de données
bin/console doctrine:database:create
bin/console doctrine:migrations:migrate --no-interaction

# 4. Assets (watch) — dans un terminal dédié
bun run dev

# 5. Serveur web (PHP sur l'hôte)
symfony serve -d

# 6. Worker Messenger (sur l'hôte en dev) — terminal dédié
symfony console messenger:consume async -vv
```

La home répond alors sur l'URL indiquée par `symfony serve` (par défaut `https://127.0.0.1:8000`).
Mailpit : interface web sur le port publié par `docker compose` (voir `docker compose ps`).

## Qualité

```bash
composer cs        # PHP-CS-Fixer (dry-run + diff)
composer cs:fix    # PHP-CS-Fixer (applique)
composer phpstan   # PHPStan (niveau max)
composer qa        # cs + phpstan + phpunit
bin/phpunit        # tests
```

> PHPStan utilise le conteneur compilé du kernel (extension `phpstan-symfony`). Si besoin,
> le régénérer : `bin/console cache:warmup --env=dev`.

## Structure (couches, flat)

```
src/
├── Domain/          # métadonnées, entités, règles métier (zéro dépendance framework)
├── Application/     # cas d'usage / handlers
├── Infrastructure/  # Doctrine, DBAL, Typesense, Mailer, Messenger
├── Http/            # contrôleurs, Twig, HTMX, API   (canal de livraison)
└── Console/         # commandes CLI, ex. crm:rebuild  (canal de livraison)
```

## Prod / conteneurs

Le `Dockerfile` (cible `app`) produit une image FrankenPHP servant le HTTP ; le **worker
Messenger réutilise la même image** avec une commande surchargée. Exemple :
[`compose.prod.yaml`](compose.prod.yaml).

```bash
docker build --target app -t crm-app .
docker compose -f compose.prod.yaml up -d   # app + worker + postgres
```

## CI

Le workflow [`.github/workflows/ci.yaml`](.github/workflows/ci.yaml) exécute, à chaque push/PR :
PHP-CS-Fixer → PHPStan → build des assets → PHPUnit (avec un service PostgreSQL).
