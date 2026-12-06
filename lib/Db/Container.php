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
 * Contêiner de informação (tabela `bimcde_containers`): estado e números de revisão **neutros de idioma**;
 * letras e rótulos saem de `StateFormatter`.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method int getTeamId()
 * @method void setTeamId(int $teamId)
 * @method string getContainerId()
 * @method void setContainerId(string $containerId)
 * @method ?int getFileidWip()
 * @method void setFileidWip(?int $fileidWip)
 * @method ?int getFileidShared()
 * @method void setFileidShared(?int $fileidShared)
 * @method ?int getFileidPublished()
 * @method void setFileidPublished(?int $fileidPublished)
 * @method string getState()
 * @method void setState(string $state)
 * @method int getSharedRev()
 * @method void setSharedRev(int $sharedRev)
 * @method int getPublishedRev()
 * @method void setPublishedRev(int $publishedRev)
 * @method int getWipVersion()
 * @method void setWipVersion(int $wipVersion)
 * @method int getArchivedRev()
 * @method void setArchivedRev(int $archivedRev)
 * @method ?string getSuitabilityCode()
 * @method void setSuitabilityCode(?string $suitabilityCode)
 * @method ?string getClassificationCode()
 * @method void setClassificationCode(?string $classificationCode)
 * @method ?string getTitle()
 * @method void setTitle(?string $title)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method string getUpdatedBy()
 * @method void setUpdatedBy(string $updatedBy)
 */
class Container extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected int $teamId = 0;
	protected string $containerId = '';
	protected ?int $fileidWip = null;
	protected ?int $fileidShared = null;
	protected ?int $fileidPublished = null;
	protected string $state = 'wip';
	protected int $sharedRev = 0;
	protected int $publishedRev = 0;
	protected int $wipVersion = 0;
	protected int $archivedRev = 0;
	protected ?string $suitabilityCode = null;
	protected ?string $classificationCode = null;
	protected ?string $title = null;
	protected ?string $description = null;
	protected int $createdAt = 0;
	protected string $createdBy = '';
	protected int $updatedAt = 0;
	protected string $updatedBy = '';

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('containerId', Types::STRING);
		$this->addType('fileidWip', Types::BIGINT);
		$this->addType('fileidShared', Types::BIGINT);
		$this->addType('fileidPublished', Types::BIGINT);
		$this->addType('state', Types::STRING);
		$this->addType('sharedRev', Types::INTEGER);
		$this->addType('publishedRev', Types::INTEGER);
		$this->addType('wipVersion', Types::INTEGER);
		$this->addType('archivedRev', Types::INTEGER);
		$this->addType('suitabilityCode', Types::STRING);
		$this->addType('classificationCode', Types::STRING);
		$this->addType('title', Types::STRING);
		$this->addType('description', Types::TEXT);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('createdBy', Types::STRING);
		$this->addType('updatedAt', Types::BIGINT);
		$this->addType('updatedBy', Types::STRING);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('teamId');
		$this->markFieldUpdated('containerId');
		$this->markFieldUpdated('state');
		$this->markFieldUpdated('sharedRev');
		$this->markFieldUpdated('publishedRev');
		$this->markFieldUpdated('wipVersion');
		$this->markFieldUpdated('archivedRev');
		$this->markFieldUpdated('createdAt');
		$this->markFieldUpdated('createdBy');
		$this->markFieldUpdated('updatedAt');
		$this->markFieldUpdated('updatedBy');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'teamId' => $this->teamId,
			'containerId' => $this->containerId,
			'fileidWip' => $this->fileidWip,
			'fileidShared' => $this->fileidShared,
			'fileidPublished' => $this->fileidPublished,
			'state' => $this->state,
			'sharedRev' => $this->sharedRev,
			'publishedRev' => $this->publishedRev,
			'wipVersion' => $this->wipVersion,
			'archivedRev' => $this->archivedRev,
			'suitabilityCode' => $this->suitabilityCode,
			'classificationCode' => $this->classificationCode,
			'title' => $this->title,
			'description' => $this->description,
			'createdAt' => $this->createdAt,
			'createdBy' => $this->createdBy,
			'updatedAt' => $this->updatedAt,
			'updatedBy' => $this->updatedBy,
		];
	}
}
