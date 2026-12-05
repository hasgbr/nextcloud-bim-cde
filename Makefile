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

# Pacote da App Store (sem assinatura: a assinatura com `occ integrity:sign-app` e a publicação são a etapa 7.5).
# Build de produção + dependências PHP sem dev, só o que o app precisa em tempo de execução
# (sem dev/, tests/, docs/, fontes do frontend, credenciais, config.php nem arquivos do git).
BUILD_DIR := build/appstore
appstore: build
	rm -rf $(BUILD_DIR) && mkdir -p $(BUILD_DIR)/$(APP_ID)
	$(COMPOSER) install --no-dev --no-interaction --optimize-autoloader
	cp -r appinfo img js css l10n lib templates vendor LICENSE CHANGELOG.md README.md openapi.json $(BUILD_DIR)/$(APP_ID)/
	find $(BUILD_DIR) \( -name '.git*' -o -name '*.map' -o -name '*.ts' -a ! -name '*.d.ts' \) -prune -exec rm -rf {} + 2>/dev/null || true
	tar -C $(BUILD_DIR) -czf $(BUILD_DIR)/$(APP_ID).tar.gz $(APP_ID)
	@echo "Pacote: $(BUILD_DIR)/$(APP_ID).tar.gz"
	$(COMPOSER) install --no-interaction

clean:
	rm -rf js css node_modules vendor
