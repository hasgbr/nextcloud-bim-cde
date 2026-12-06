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
 * Decisão registrada sobre um contêiner (tabela `bimcde_container_revisions`). **Somente inserção**: o mapper
 * recusa update e delete. Guarda o estado, o número da revisão e da versão (neutros), quem decidiu e o hash.
 *
 * @method int getContainerId()
 * @method void setContainerId(int $containerId)
 * @method string getState()
 * @method void setState(string $state)
 * @method int getRevNumber()
 * @method void setRevNumber(int $revNumber)
 * @method int getVersionNumber()
 * @method void setVersionNumber(int $versionNumber)
 * @method ?int getFileid()
 * @method void setFileid(?int $fileid)
 * @method ?string getNcVersionId()
 * @method void setNcVersionId(?string $ncVersionId)
 * @method ?string getSha256()
 * @method void setSha256(?string $sha256)
 * @method ?int getSize()
 * @method void setSize(?int $size)
 * @method string getActorUid()
 * @method void setActorUid(string $actorUid)
 * @method int getDecidedAt()
 * @method void setDecidedAt(int $decidedAt)
 * @method string getDecision()
 * @method void setDecision(string $decision)
 * @method ?string getComment()
 * @method void setComment(?string $comment)
 * @method ?array getChecklistResult()
 * @method void setChecklistResult(?array $checklistResult)
 */
class ContainerRevision extends Entity implements JsonSerializable {
	protected int $containerId = 0;
	protected string $state = '';
	protected int $revNumber = 0;
	protected int $versionNumber = 0;
	protected ?int $fileid = null;
	protected ?string $ncVersionId = null;
	protected ?string $sha256 = null;
	protected ?int $size = null;
	protected string $actorUid = '';
	protected int $decidedAt = 0;
	protected string $decision = '';
	protected ?string $comment = null;
	protected ?array $checklistResult = null;

	public function __construct() {
		$this->addType('containerId', Types::BIGINT);
		$this->addType('state', Types::STRING);
		$this->addType('revNumber', Types::INTEGER);
		$this->addType('versionNumber', Types::INTEGER);
		$this->addType('fileid', Types::BIGINT);
		$this->addType('ncVersionId', Types::STRING);
		$this->addType('sha256', Types::STRING);
		$this->addType('size', Types::BIGINT);
		$this->addType('actorUid', Types::STRING);
		$this->addType('decidedAt', Types::BIGINT);
		$this->addType('decision', Types::STRING);
		$this->addType('comment', Types::TEXT);
		$this->addType('checklistResult', Types::JSON);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('containerId');
		$this->markFieldUpdated('state');
		$this->markFieldUpdated('revNumber');
		$this->markFieldUpdated('versionNumber');
		$this->markFieldUpdated('actorUid');
		$this->markFieldUpdated('decidedAt');
		$this->markFieldUpdated('decision');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'containerId' => $this->containerId,
			'state' => $this->state,
			'revNumber' => $this->revNumber,
			'versionNumber' => $this->versionNumber,
			'fileid' => $this->fileid,
			'ncVersionId' => $this->ncVersionId,
			'sha256' => $this->sha256,
			'size' => $this->size,
			'actorUid' => $this->actorUid,
			'decidedAt' => $this->decidedAt,
			'decision' => $this->decision,
			'comment' => $this->comment,
			'checklistResult' => $this->checklistResult,
		];
	}
}
