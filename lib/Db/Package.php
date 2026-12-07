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
 * Pacote de entrega (decisão B, etapa 5.5): reúne revisões compartilhadas e é decidido inteiro.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getMilestone()
 * @method void setMilestone(?string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method ?string getSubmittedBy()
 * @method void setSubmittedBy(?string $v)
 * @method ?int getSubmittedAt()
 * @method void setSubmittedAt(?int $v)
 * @method ?string getAuthorizedBy()
 * @method void setAuthorizedBy(?string $v)
 * @method ?int getAuthorizedAt()
 * @method void setAuthorizedAt(?int $v)
 * @method ?string getAuthorizeComment()
 * @method void setAuthorizeComment(?string $v)
 * @method ?string getDecidedBy()
 * @method void setDecidedBy(?string $v)
 * @method ?int getDecidedAt()
 * @method void setDecidedAt(?int $v)
 * @method ?string getDecisionComment()
 * @method void setDecisionComment(?string $v)
 * @method ?string getRejectStage()
 * @method void setRejectStage(?string $v)
 * @method ?string getError()
 * @method void setError(?string $v)
 * @method ?int getTouchedAt()
 * @method void setTouchedAt(?int $v)
 */
class Package extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected string $title = '';
	protected ?string $milestone = null;
	protected string $status = '';
	protected string $createdBy = '';
	protected int $createdAt = 0;
	protected ?string $submittedBy = null;
	protected ?int $submittedAt = null;
	protected ?string $authorizedBy = null;
	protected ?int $authorizedAt = null;
	protected ?string $authorizeComment = null;
	protected ?string $decidedBy = null;
	protected ?int $decidedAt = null;
	protected ?string $decisionComment = null;
	protected ?string $rejectStage = null;
	protected ?string $error = null;
	protected ?int $touchedAt = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('title', Types::STRING);
		$this->addType('milestone', Types::STRING);
		$this->addType('status', Types::STRING);
		$this->addType('createdBy', Types::STRING);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('submittedBy', Types::STRING);
		$this->addType('submittedAt', Types::BIGINT);
		$this->addType('authorizedBy', Types::STRING);
		$this->addType('authorizedAt', Types::BIGINT);
		$this->addType('authorizeComment', Types::TEXT);
		$this->addType('decidedBy', Types::STRING);
		$this->addType('decidedAt', Types::BIGINT);
		$this->addType('decisionComment', Types::TEXT);
		$this->addType('rejectStage', Types::STRING);
		$this->addType('error', Types::TEXT);
		$this->addType('touchedAt', Types::BIGINT);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('title');
		$this->markFieldUpdated('status');
		$this->markFieldUpdated('createdBy');
		$this->markFieldUpdated('createdAt');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'title' => $this->title,
			'milestone' => $this->milestone,
			'status' => $this->status,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
			'submittedBy' => $this->submittedBy,
			'submittedAt' => $this->submittedAt,
			'authorizedBy' => $this->authorizedBy,
			'authorizedAt' => $this->authorizedAt,
			'authorizeComment' => $this->authorizeComment,
			'decidedBy' => $this->decidedBy,
			'decidedAt' => $this->decidedAt,
			'decisionComment' => $this->decisionComment,
			'rejectStage' => $this->rejectStage,
			'error' => $this->error,
			'touchedAt' => $this->touchedAt,
		];
	}
}
