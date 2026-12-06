<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * Aviso de prazo já enviado para um apontamento (`bimcde_due_notices`).
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method int getDueDate()
 * @method void setDueDate(int $dueDate)
 * @method int getNotifiedAt()
 * @method void setNotifiedAt(int $notifiedAt)
 */
class DueNotice extends Entity {
	protected string $topicGuid = '';
	protected string $kind = '';
	protected int $dueDate = 0;
	protected int $notifiedAt = 0;

	public function __construct() {
		$this->addType('topicGuid', Types::STRING);
		$this->addType('kind', Types::STRING);
		$this->addType('dueDate', Types::BIGINT);
		$this->addType('notifiedAt', Types::BIGINT);
		// o setter ignora valores iguais ao inicial; sem isto um campo em 0 não entraria no INSERT
		$this->markFieldUpdated('topicGuid');
		$this->markFieldUpdated('kind');
		$this->markFieldUpdated('dueDate');
		$this->markFieldUpdated('notifiedAt');
	}
}
