<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use OCA\BimCde\Service\AppSetup;
use OCP\IL10N;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Passo de instalação: ao ativar o app pela primeira vez, cria e protege a conta de serviço `cde`
 * se ela ainda não existir. Contas que já existem não são tocadas (podem ser de pessoas): para
 * protegê-las o administrador usa Administração › CDE BIM ou `occ bimcde:setup --adopt-account`.
 * Desligue com `occ config:app:set bimcde auto_provision --value=0`.
 */
class ProvisionServiceAccount implements IRepairStep {
	public function __construct(
		private readonly AppSetup $setup,
		private readonly IL10N $l,
	) {
	}

	public function getName(): string {
		return $this->l->t('Create and protect the CDE BIM service account');
	}

	public function run(IOutput $output): void {
		$warning = $this->setup->provisionOnInstall();
		if ($warning !== null) {
			$output->warning($warning);
		}
	}
}
