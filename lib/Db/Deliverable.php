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
 * Entregável previsto no plano de entregas (tabela `bimcde_deliverables`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method int getTeamId()
 * @method void setTeamId(int $teamId)
 * @method string getContainerCode()
 * @method void setContainerCode(string $containerCode)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getMilestone()
 * @method void setMilestone(?string $milestone)
 * @method ?string getDueDate()
 * @method void setDueDate(?string $dueDate)
 * @method ?string getResponsible()
 * @method void setResponsible(?string $responsible)
 * @method string getTargetState()
 * @method void setTargetState(string $targetState)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string getUpdatedBy()
 * @method void setUpdatedBy(string $updatedBy)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Deliverable extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected int $teamId = 0;
	protected string $containerCode = '';
	protected string $title = '';
	protected ?string $milestone = null;
	protected ?string $dueDate = null;
	protected ?string $responsible = null;
	protected string $targetState = 'shared';
	protected string $createdBy = '';
	protected int $createdAt = 0;
	protected string $updatedBy = '';
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('containerCode', Types::STRING);
		$this->addType('title', Types::STRING);
		$this->addType('milestone', Types::STRING);
		$this->addType('dueDate', Types::STRING);
		$this->addType('responsible', Types::STRING);
		$this->addType('targetState', Types::STRING);
		$this->addType('createdBy', Types::STRING);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('updatedBy', Types::STRING);
		$this->addType('updatedAt', Types::BIGINT);
		foreach (['projectId', 'teamId', 'containerCode', 'title', 'targetState', 'createdBy', 'createdAt', 'updatedBy', 'updatedAt'] as $f) {
			$this->markFieldUpdated($f);
		}
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'teamId' => $this->teamId,
			'containerCode' => $this->containerCode,
			'title' => $this->title,
			'milestone' => $this->milestone,
			'dueDate' => $this->dueDate,
			'responsible' => $this->responsible,
			'targetState' => $this->targetState,
		];
	}
}
