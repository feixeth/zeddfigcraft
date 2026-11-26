# SPDX-FileCopyrightText: 2026 ZEDD
# SPDX-License-Identifier: AGPL-3.0-or-later

APP_ID := zeddfigcraft
VERSION := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
COMPOSE ?= docker compose -f docker-compose.dev.yml
OCC := $(COMPOSE) exec -T -u www-data nextcloud php occ
NC_PORT ?= 8097
# Node recent enough for @nextcloud/eslint-config (22.14+), whatever the local one is
NODE_IMAGE ?= node:24-slim
BUILD_DIR := build
PACKAGE_DIR := $(BUILD_DIR)/appstore/$(APP_ID)
TARBALL := $(BUILD_DIR)/$(APP_ID)-$(VERSION).tar.gz
# Packed by GNU tar in a Linux container: the tar of macOS adds AppleDouble entries ("._*") that make Nextcloud
# refuse the app ("Extracted app ... has more than 1 folder").
PACK = docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR)/$(BUILD_DIR)/appstore:/src:ro" -v "$(CURDIR)/$(BUILD_DIR):/out" $(NODE_IMAGE) \
	sh -c 'tar -C /src --no-xattrs --no-acls --no-selinux --owner=0 --group=0 --numeric-owner --sort=name --exclude="._*" --exclude=.DS_Store -cf - $(APP_ID) | gzip -9n > /out/$(notdir $(TARBALL))'

.DEFAULT_GOAL := help

.PHONY: l10n l10n-js
.PHONY: help dev dev-down dev-reset occ build watch fetch-figcraft test test-unit test-js lint lint-php lint-js typecheck psalm cs-fix check dist check-archive clean

help: ## Cette aide
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | sed 's/:.*## /\t/' | column -t -s "$$(printf '\t')"

## ---- Développement ---------------------------------------------------------

dev: figcraft-web/host-page.json ## Démarre Nextcloud + MariaDB et active l'app (NC_VERSION=33 pour une autre version)
	$(COMPOSE) up -d
	$(COMPOSE) exec -T nextcloud chown www-data:www-data /var/www/html/custom_apps
	@until $(OCC) status 2>/dev/null | grep -q "installed: true"; do sleep 3; done
	$(OCC) config:system:set overwrite.cli.url --value=http://localhost:$(NC_PORT)
	-$(OCC) app:disable firstrunwizard
	$(OCC) app:enable $(APP_ID)
	@echo "Nextcloud : http://localhost:$(NC_PORT) (admin/admin)"

dev-down: ## Arrête l'environnement de dev
	$(COMPOSE) down

dev-reset: ## Repart de zéro (supprime les volumes)
	$(COMPOSE) down -v

occ: ## make occ ARGS="app:list"
	$(OCC) $(ARGS)

build: ## Compile le frontend (js/)
	@[ -d node_modules ] || npm ci
	npm run build

watch: ## Recompile le frontend à chaque modification
	@[ -d node_modules ] || npm ci
	npm run watch

fetch-figcraft: ## (Re)place dans figcraft-web/ la build web FigCraft épinglée dans FIGCRAFT_VERSION (SHA-256 vérifié)
	scripts/fetch-figcraft-web.sh

figcraft-web/host-page.json:
	scripts/fetch-figcraft-web.sh

## ---- Tests et qualité ------------------------------------------------------

test: test-unit test-js ## Tests PHP et JS (sans Nextcloud)

test-unit: ## PHPUnit, sans Nextcloud
	composer install --no-interaction --prefer-dist
	vendor/bin/phpunit -c tests/phpunit.xml --testsuite unit

test-js: ## vitest
	@[ -d node_modules ] || npm ci
	npm test

lint: lint-php lint-js typecheck psalm ## Tout le contrôle statique

lint-php: ## php-cs-fixer (nextcloud/coding-standard), sans modifier
	vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Applique php-cs-fixer
	vendor/bin/php-cs-fixer fix

psalm: ## Psalm, niveau 3, contre l'API de Nextcloud 33 (la plus ancienne visée)
	vendor/bin/psalm --no-cache --threads=4

lint-js: ## ESLint (@nextcloud/eslint-config) dans un conteneur Node récent
	docker run --rm -v "$(CURDIR)":/app -w /app $(NODE_IMAGE) npx --no-install eslint src tests-js

typecheck: ## vue-tsc
	@[ -d node_modules ] || npm ci
	npm run typecheck

l10n: ## Vérifie que chaque texte est traduit (l10n/fr.json) et que l10n/fr.js est à jour
	python3 -I tools/l10n.py check

l10n-js: ## Régénère l10n/fr.js depuis l10n/fr.json
	python3 -I tools/l10n.py js

check: lint test l10n ## Ce qu'il faut avant de commiter (sans l'instance de dev)

## ---- Paquet ----------------------------------------------------------------

dist: ## Archive build/zeddfigcraft-<version>.tar.gz, build FigCraft épinglée incluse
	@xmllint --noout appinfo/info.xml
	@# only the pinned release goes out, never a local build (fetch-figcraft-web.sh --build)
	@cmp -s FIGCRAFT_VERSION figcraft-web/FIGCRAFT_VERSION || { echo "figcraft-web/ is not the pinned build: run make fetch-figcraft"; exit 1; }
	$(MAKE) build
	rm -rf $(BUILD_DIR)/appstore && mkdir -p $(PACKAGE_DIR)
	rsync -a --exclude='*.map' --exclude='._*' --exclude='.DS_Store' appinfo lib img js templates assets figcraft-web FIGCRAFT_VERSION LICENSE LICENSES README.md CHANGELOG.md $(PACKAGE_DIR)/
	@[ ! -d l10n ] || [ -z "$$(ls l10n)" ] || rsync -a l10n $(PACKAGE_DIR)/
	@bad=$$(find $(PACKAGE_DIR) \( -name node_modules -o -name tests -o -name tests-js -o -name src -o -name vendor -o -name '*.map' -o -name '.git*' \) | head -5); [ -z "$$bad" ] || { echo "fichiers de dev dans l'archive : $$bad"; exit 1; }
	python3 -I scripts/check-archive.py $(PACKAGE_DIR) --app $(APP_ID)
	$(PACK)
	$(MAKE) check-archive
	@echo "$(TARBALL)  ($$(du -h $(TARBALL) | cut -f1))"
	@shasum -a 256 $(TARBALL)

check-archive: ## L'archive ne contient que zeddfigcraft/, ni ._* ni .DS_Store
	python3 -I scripts/check-archive.py $(TARBALL) --app $(APP_ID)

clean: ## Supprime build/ et js/
	rm -rf build js
