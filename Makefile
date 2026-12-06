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

# Pacote instalável (e da App Store): build de produção, só o que o app precisa em tempo de execução.
# O app não tem dependências PHP de runtime (o Nextcloud carrega `lib/` pelo namespace), então o
# pacote não leva `vendor/`, `dev/`, `tests/`, `docs/`, fontes do frontend, credenciais nem `.git`.
# Gera `build/appstore/bimcde-<versão>.tar.gz` (a pasta raiz do arquivo se chama `bimcde`, como o
# Nextcloud exige) e o `.sha256`. A assinatura (`occ integrity:sign-app`) e a publicação na loja
# são a etapa 7.5.
VERSION := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)
BUILD_DIR := build/appstore
PACKAGE := $(BUILD_DIR)/$(APP_ID)-$(VERSION).tar.gz
# `js/` e `css/` são limpos antes: o build do Vite não esvazia a pasta e acumularia chunks antigos no pacote
appstore:
	rm -rf js css
	$(MAKE) build
	rm -rf $(BUILD_DIR) && mkdir -p $(BUILD_DIR)/$(APP_ID)
	cp -r appinfo img js css l10n lib templates LICENSE CHANGELOG.md README.md openapi.json $(BUILD_DIR)/$(APP_ID)/
	find $(BUILD_DIR) \( -name '.git*' -o -name '*.map' \) -prune -exec rm -rf {} +
	tar -C $(BUILD_DIR) -czf $(PACKAGE) $(APP_ID)
	cd $(BUILD_DIR) && sha256sum $(APP_ID)-$(VERSION).tar.gz > $(APP_ID)-$(VERSION).tar.gz.sha256
	@echo "Pacote: $(PACKAGE)"

clean:
	rm -rf js css node_modules vendor
