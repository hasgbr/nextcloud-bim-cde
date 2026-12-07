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
 * Pedido de revisão de um contêiner (decisão A): o conteúdo congelado em `_STAGING` e o andamento até a
 * decisão. Códigos de estado em inglês, neutros de idioma (ver `ContainerStateMachine`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $v)
 * @method int getContainerId()
 * @method void setContainerId(int $v)
 * @method int getTeamId()
 * @method void setTeamId(int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?int getOpenSlot()
 * @method void setOpenSlot(?int $v)
 * @method string getExt()
 * @method void setExt(string $v)
 * @method ?int getSourceFileid()
 * @method void setSourceFileid(?int $v)
 * @method int getTargetRev()
 * @method void setTargetRev(int $v)
 * @method ?string getSha256()
 * @method void setSha256(?string $v)
 * @method ?int getSize()
 * @method void setSize(?int $v)
 * @method string getSubmittedBy()
 * @method void setSubmittedBy(string $v)
 * @method int getSubmittedAt()
 * @method void setSubmittedAt(int $v)
 * @method ?string getDecidedBy()
 * @method void setDecidedBy(?string $v)
 * @method ?int getDecidedAt()
 * @method void setDecidedAt(?int $v)
 * @method ?string getComment()
 * @method void setComment(?string $v)
 * @method ?array<mixed> getChecklistResult()
 * @method void setChecklistResult(?array<mixed> $v)
 * @method ?int getTouchedAt()
 * @method void setTouchedAt(?int $v)
 * @method ?array<mixed> getProposed()
 * @method void setProposed(?array<mixed> $v)
 * @method ?string getError()
 * @method void setError(?string $v)
 */
class Review extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected int $containerId = 0;
	protected int $teamId = 0;
	protected string $status = '';
	protected ?int $openSlot = null;
	protected string $ext = '';
	protected ?int $sourceFileid = null;
	protected int $targetRev = 1;
	protected ?string $sha256 = null;
	protected ?int $size = null;
	protected string $submittedBy = '';
	protected int $submittedAt = 0;
	protected ?string $decidedBy = null;
	protected ?int $decidedAt = null;
	protected ?string $comment = null;
	protected ?array $checklistResult = null;
	protected ?string $error = null;
	/** @var ?int último avanço do pedido, em microssegundos (base do job de recuperação) */
	protected ?int $touchedAt = null;
	/** @var ?array<mixed> metadados propostos no envio; só vão para o contêiner na aprovação */
	protected ?array $proposed = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('containerId', Types::BIGINT);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('status', Types::STRING);
		$this->addType('openSlot', Types::SMALLINT);
		$this->addType('ext', Types::STRING);
		$this->addType('sourceFileid', Types::BIGINT);
		$this->addType('targetRev', Types::INTEGER);
		$this->addType('sha256', Types::STRING);
		$this->addType('size', Types::BIGINT);
		$this->addType('submittedBy', Types::STRING);
		$this->addType('submittedAt', Types::BIGINT);
		$this->addType('decidedBy', Types::STRING);
		$this->addType('decidedAt', Types::BIGINT);
		$this->addType('comment', Types::TEXT);
		$this->addType('checklistResult', Types::JSON);
		$this->addType('error', Types::TEXT);
		$this->addType('touchedAt', Types::BIGINT);
		$this->addType('proposed', Types::JSON);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('containerId');
		$this->markFieldUpdated('teamId');
		$this->markFieldUpdated('status');
		$this->markFieldUpdated('ext');
		$this->markFieldUpdated('targetRev');
		$this->markFieldUpdated('submittedBy');
		$this->markFieldUpdated('submittedAt');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'containerId' => $this->containerId,
			'teamId' => $this->teamId,
			'status' => $this->status,
			'ext' => $this->ext,
			'sourceFileid' => $this->sourceFileid,
			'targetRev' => $this->targetRev,
			'sha256' => $this->sha256,
			'size' => $this->size,
			'submittedBy' => $this->submittedBy,
			'submittedAt' => $this->submittedAt,
			'decidedBy' => $this->decidedBy,
			'decidedAt' => $this->decidedAt,
			'comment' => $this->comment,
			'checklistResult' => $this->checklistResult,
			'error' => $this->error,
		];
	}
}
