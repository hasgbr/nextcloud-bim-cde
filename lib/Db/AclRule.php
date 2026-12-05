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
 * Regra fina da camada 2 (máscara de storage, ADR-001; tabela `bimcde_acl_rules`). `path` é relativo à raiz da obra, sem barras nas pontas; `null` = raiz. A regra vale para um papel (`role`) e/ou uma equipe (`teamId`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method ?string getRole()
 * @method void setRole(?string $role)
 * @method ?int getTeamId()
 * @method void setTeamId(?int $teamId)
 * @method ?string getPath()
 * @method void setPath(?string $path)
 * @method int getPermissions()
 * @method void setPermissions(int $permissions)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 */
class AclRule extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected ?string $role = null;
	protected ?int $teamId = null;
	protected ?string $path = null;
	protected int $permissions = 0;
	protected int $createdAt = 0;
	protected string $createdBy = '';

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('role', Types::STRING);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('path', Types::STRING);
		$this->addType('permissions', Types::INTEGER);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('createdBy', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('permissions');
		$this->markFieldUpdated('createdAt');
		$this->markFieldUpdated('createdBy');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'role' => $this->role,
			'teamId' => $this->teamId,
			'path' => $this->path,
			'permissions' => $this->permissions,
			'createdAt' => $this->createdAt,
			'createdBy' => $this->createdBy,
		];
	}
}
