# Makefile — raccourcis dev/qualité. `make` (ou `make help`) liste les cibles.

.DEFAULT_GOAL := help
SF := symfony console
# PHP hôte peut dépasser la version supportée déclarée par php-cs-fixer.
export PHP_CS_FIXER_IGNORE_ENV := 1

## —— Aide ———————————————————————————————————————————————————————————
.PHONY: help
help: ## Affiche cette aide
	@grep -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

## —— Environnement ——————————————————————————————————————————————————
.PHONY: up
up: ## Démarre les services de support (postgres, mailpit)
	docker compose up -d

.PHONY: down
down: ## Arrête les services de support
	docker compose down

.PHONY: install
install: ## Installe les dépendances (PHP + front)
	composer install
	bun install

.PHONY: serve
serve: ## Serveur web local (PHP sur l'hôte)
	symfony serve -d

.PHONY: stop
stop: ## Arrête le serveur web local
	symfony server:stop

.PHONY: dev
dev: ## Assets en watch (Vite)
	bun run dev

.PHONY: worker
worker: ## Worker Messenger (async)
	$(SF) messenger:consume async -vv

.PHONY: migrate
migrate: ## Applique les migrations Doctrine
	$(SF) doctrine:migrations:migrate --no-interaction

# Les tables « e_* » portent des FK vers `users` : sans les tables techniques, le rebuild
# échoue (SQLSTATE 42P01). Les migrations passent donc AVANT tout rebuild, y compris en test.
.PHONY: db-test
db-test: ## Prépare la base de test (création + migrations)
	$(SF) doctrine:database:create --if-not-exists --env=test
	$(SF) doctrine:migrations:migrate --no-interaction --env=test

.PHONY: cc
cc: ## Vide le cache
	$(SF) cache:clear

## —— Qualité ————————————————————————————————————————————————————————
.PHONY: cs
cs: ## PHP-CS-Fixer (dry-run + diff)
	vendor/bin/php-cs-fixer check --diff

.PHONY: cs-fix
cs-fix: ## PHP-CS-Fixer (applique)
	vendor/bin/php-cs-fixer fix

.PHONY: stan
stan: ## PHPStan (niveau max)
	$(SF) cache:warmup --env=dev
	vendor/bin/phpstan analyse --no-progress

.PHONY: test
test: db-test ## PHPUnit (prépare la base de test au préalable)
	bin/phpunit

.PHONY: qa
qa: cs stan test ## Chaîne qualité complète (cs + stan + test)

## —— Conteneurs —————————————————————————————————————————————————————
.PHONY: build
build: ## Construit l'image de prod (FrankenPHP)
	docker build --target app -t crm-app .
