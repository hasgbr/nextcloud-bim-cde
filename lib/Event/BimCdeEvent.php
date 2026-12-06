<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

use OCP\EventDispatcher\Event;

/**
 * Base dos eventos de domínio do app (etapa 4.1). Cada serviço dispara o evento **depois** de gravar
 * (e confirmar a transação); notificações (4.2), Activity e e-mail (4.3) são ouvintes deles.
 *
 * Os eventos só carregam dados neutros de idioma (códigos, uids, GUIDs, números): o texto é montado
 * por quem os consome, no idioma do destinatário. `actor` nulo = ação do sistema (job de prazos).
 */
abstract class BimCdeEvent extends Event {
	public function __construct(
		private readonly int $projectId,
		private readonly string $projectCode,
		private readonly ?string $actor,
	) {
		parent::__construct();
	}

	public function getProjectId(): int {
		return $this->projectId;
	}

	public function getProjectCode(): string {
		return $this->projectCode;
	}

	/** uid de quem fez a ação; nulo quando foi o sistema */
	public function getActor(): ?string {
		return $this->actor;
	}
}
