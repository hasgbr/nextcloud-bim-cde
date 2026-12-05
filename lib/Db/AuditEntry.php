<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * Registro de auditoria (tabela `bimcde_audit`). **Somente inserção**: o mapper recusa update e delete.
 *
 * @method ?int getProjectId()
 * @method void setProjectId(?int $projectId)
 * @method ?string getActorUid()
 * @method void setActorUid(?string $actorUid)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method ?string getObjectType()
 * @method void setObjectType(?string $objectType)
 * @method ?string getObjectId()
 * @method void setObjectId(?string $objectId)
 * @method ?array getData()
 * @method void setData(?array $data)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class AuditEntry extends Entity implements JsonSerializable {
	protected ?int $projectId = null;
	protected ?string $actorUid = null;
	protected string $action = '';
	protected ?string $objectType = null;
	protected ?string $objectId = null;
	protected ?array $data = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('actorUid', Types::STRING);
		$this->addType('action', Types::STRING);
		$this->addType('objectType', Types::STRING);
		$this->addType('objectId', Types::STRING);
		$this->addType('data', Types::JSON);
		$this->addType('createdAt', Types::BIGINT);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('action');
		$this->markFieldUpdated('createdAt');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'actorUid' => $this->actorUid,
			'action' => $this->action,
			'objectType' => $this->objectType,
			'objectId' => $this->objectId,
			'data' => $this->data,
			'createdAt' => $this->createdAt,
		];
	}
}
