# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Alvos de conveniência. O npm precisa ser a versão 11 (ver docs/architecture.md).
NPM ?= npx -y npm@11
COMPOSER ?= composer
APP_ID := bimcde

.PHONY: all deps build dev test lint appstore clean

all: deps build

deps:
	$(COMPOSER) install --no-interaction
	$(NPM) ci --no-audit --no-fund

build:
	$(NPM) run build

dev:
	$(NPM) run watch

lint:
	$(COMPOSER) run lint
	$(NPM) run lint

test:
	$(NPM) test

# Pacote da App Store: build de produção, sem dev/tests/docs, assinado. Implementado na etapa 7.5.
appstore:
	@echo "make appstore: implementado na etapa 7.5 (ver docs/PLANO.md)" && exit 1

clean:
	rm -rf js css node_modules vendor
