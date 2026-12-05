<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Grava a trilha de auditoria do app (somente inserção; ISO 19650-2 §5.1.7 e 19650-5).
 *
 * Guarda o uid do ator, nunca o nome exibido (LGPD, R-19): o nome é resolvido na exibição.
 * `actor` nulo = ação do sistema (job, occ sem usuário).
 */
class AuditService {
	public function __construct(
		private readonly AuditEntryMapper $mapper,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @param string $action código estável em inglês, ex. `project.created`, `member.added`
	 * @param array<string, mixed> $data detalhes (sem dados sensíveis; JSON)
	 */
	public function log(?int $projectId, ?string $actor, string $action, ?string $objectType = null, ?string $objectId = null, array $data = []): AuditEntry {
		$e = new AuditEntry();
		$e->setProjectId($projectId);
		$e->setActorUid($actor);
		$e->setAction($action);
		$e->setObjectType($objectType);
		$e->setObjectId($objectId);
		$e->setData($data === [] ? null : $data);
		$e->setCreatedAt($this->time->getTime());
		return $this->mapper->insert($e);
	}
}
