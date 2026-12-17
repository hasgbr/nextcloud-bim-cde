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
 * Compartilhamento nativo criado e gerenciado pelo app para uma obra (tabela `bimcde_shares`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method ?int getTeamId()
 * @method void setTeamId(?int $teamId)
 * @method ?int getNcShareId()
 * @method void setNcShareId(?int $ncShareId)
 * @method ?string getGroupId()
 * @method void setGroupId(?string $groupId)
 * @method int getPermissions()
 * @method void setPermissions(int $permissions)
 */
class ProjectShare extends Entity implements JsonSerializable {
	public const KIND_ROOT = 'root';
	public const KIND_PUBLISHED = 'published';
	public const KIND_WIP = 'wip';
	public const KIND_MGMT = 'mgmt';
	public const KIND_REF = 'ref';
	/** Compartilhado e Arquivado só têm share quando a aba "Permissões" dá algo além do padrão (ADR-011). */
	public const KIND_SHARED = 'shared';
	public const KIND_ARCHIVED = 'archived';

	protected int $projectId = 0;
	protected string $kind = '';
	protected ?int $teamId = null;
	protected ?int $ncShareId = null;
	protected ?string $groupId = null;
	protected int $permissions = 0;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('kind', Types::STRING);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('ncShareId', Types::BIGINT);
		$this->addType('groupId', Types::STRING);
		$this->addType('permissions', Types::INTEGER);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('kind');
		$this->markFieldUpdated('permissions');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'kind' => $this->kind,
			'teamId' => $this->teamId,
			'ncShareId' => $this->ncShareId,
			'groupId' => $this->groupId,
			'permissions' => $this->permissions,
		];
	}
}
