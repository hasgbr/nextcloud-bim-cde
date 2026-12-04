<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Ponto de entrada do app no Nextcloud.
 *
 * `register()` só declara serviços, listeners e integrações (roda cedo, sem usuário/sessão);
 * `boot()` roda depois que todos os apps foram registrados. Nas etapas seguintes os listeners
 * (storage wrapper, shares, exclusão de usuário etc.) são registrados aqui; ver docs/research/.
 */
class Application extends App implements IBootstrap {
	/** ID do app: igual ao nome da pasta e a `<id>` em appinfo/info.xml. Imutável após publicação. */
	public const APP_ID = 'bimcde';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	/**
	 * Registra serviços e listeners do app.
	 *
	 * @param IRegistrationContext $context contexto de registro do Nextcloud
	 */
	public function register(IRegistrationContext $context): void {
	}

	/**
	 * Inicialização após o registro de todos os apps.
	 *
	 * @param IBootContext $context contexto de boot do Nextcloud
	 */
	public function boot(IBootContext $context): void {
	}
}
