<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/**
 * Base das opções de Activity do app (Configurações pessoais › Notificações, grupo "CDE BIM"): o
 * usuário escolhe, por tipo, aparecer no fluxo de atividades e/ou receber e-mail. O sino é à parte
 * (sempre ligado, ver `docs/notifications.md`), então a opção de notificação do Activity fica desligada.
 */
abstract class Setting extends ActivitySettings {
	public function __construct(
		protected readonly IL10N $l,
	) {
	}

	public function getGroupIdentifier(): string {
		return 'bimcde';
	}

	public function getGroupName(): string {
		return $this->l->t('CDE BIM');
	}

	/** O app Activity do NC 35 não filtra o fluxo pela escolha do usuário; não se oferece uma caixa que nada faz. */
	public function canChangeStream(): bool {
		return false;
	}

	public function isDefaultEnabledStream(): bool {
		return true;
	}

	public function canChangeMail(): bool {
		return true;
	}

	public function canChangeNotification(): bool {
		return false;
	}

	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}
