<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Settings;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\AppSetup;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Administração › CDE BIM: configuração inicial assistida (conta de serviço, quem cria obras,
 * retenção). A página só mostra o estado; as ações usam `SetupController` (só administradores).
 */
class Admin implements ISettings {
	public function __construct(
		private readonly AppSetup $setup,
		private readonly IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('setup', $this->setup->status());
		Util::addScript(Application::APP_ID, 'bimcde-admin');
		// sem o CSS da página os componentes do Nextcloud aparecem sem estilo (botões e caixas nativos)
		Util::addStyle(Application::APP_ID, 'bimcde-admin');
		return new TemplateResponse(Application::APP_ID, 'admin', [], '');
	}

	public function getSection(): string {
		return AdminSection::ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
