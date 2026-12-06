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
 * Apontamento (tópico BCF) de uma obra (tabela `bimcde_topics`).
 *
 * @method string getGuid()
 * @method void setGuid(string $guid)
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 *
 * @method int getSeq()
 * @method void setSeq(int $seq)
 *
 * @method string getServerAssignedId()
 * @method void setServerAssignedId(string $serverAssignedId)
 *
 * @method string getTopicType()
 * @method void setTopicType(string $topicType)
 *
 * @method string getTopicStatus()
 * @method void setTopicStatus(string $topicStatus)
 *
 * @method string getTitle()
 * @method void setTitle(string $title)
 *
 * @method ?string getPriority()
 * @method void setPriority(?string $priority)
 *
 * @method ?int getIndexNo()
 * @method void setIndexNo(?int $indexNo)
 *
 * @method ?array getLabels()
 * @method void setLabels(?array $labels)
 *
 * @method int getCreationDate()
 * @method void setCreationDate(int $creationDate)
 *
 * @method string getCreationAuthor()
 * @method void setCreationAuthor(string $creationAuthor)
 *
 * @method ?int getModifiedDate()
 * @method void setModifiedDate(?int $modifiedDate)
 *
 * @method ?string getModifiedAuthor()
 * @method void setModifiedAuthor(?string $modifiedAuthor)
 *
 * @method ?string getAssignedTo()
 * @method void setAssignedTo(?string $assignedTo)
 *
 * @method ?string getStage()
 * @method void setStage(?string $stage)
 *
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 *
 * @method ?int getDueDate()
 * @method void setDueDate(?int $dueDate)
 */
class Topic extends Entity implements JsonSerializable {
	protected string $guid = '';
	protected int $projectId = 0;
	protected int $seq = 0;
	protected string $serverAssignedId = '';
	protected string $topicType = '';
	protected string $topicStatus = '';
	protected string $title = '';
	protected ?string $priority = null;
	protected ?int $indexNo = null;
	protected ?array $labels = null;
	protected int $creationDate = 0;
	protected string $creationAuthor = '';
	protected ?int $modifiedDate = null;
	protected ?string $modifiedAuthor = null;
	protected ?string $assignedTo = null;
	protected ?string $stage = null;
	protected ?string $description = null;
	protected ?int $dueDate = null;

	public function __construct() {
		$this->addType('guid', Types::STRING);
		$this->addType('projectId', Types::BIGINT);
		$this->addType('seq', Types::INTEGER);
		$this->addType('serverAssignedId', Types::STRING);
		$this->addType('topicType', Types::STRING);
		$this->addType('topicStatus', Types::STRING);
		$this->addType('title', Types::STRING);
		$this->addType('priority', Types::STRING);
		$this->addType('indexNo', Types::INTEGER);
		$this->addType('labels', Types::JSON);
		$this->addType('creationDate', Types::BIGINT);
		$this->addType('creationAuthor', Types::STRING);
		$this->addType('modifiedDate', Types::BIGINT);
		$this->addType('modifiedAuthor', Types::STRING);
		$this->addType('assignedTo', Types::STRING);
		$this->addType('stage', Types::STRING);
		$this->addType('description', Types::TEXT);
		$this->addType('dueDate', Types::BIGINT);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('guid');
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('seq');
		$this->markFieldUpdated('serverAssignedId');
		$this->markFieldUpdated('topicType');
		$this->markFieldUpdated('topicStatus');
		$this->markFieldUpdated('title');
		$this->markFieldUpdated('creationDate');
		$this->markFieldUpdated('creationAuthor');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'guid' => $this->guid,
			'projectId' => $this->projectId,
			'seq' => $this->seq,
			'serverAssignedId' => $this->serverAssignedId,
			'topicType' => $this->topicType,
			'topicStatus' => $this->topicStatus,
			'title' => $this->title,
			'priority' => $this->priority,
			'indexNo' => $this->indexNo,
			'labels' => $this->labels,
			'creationDate' => $this->creationDate,
			'creationAuthor' => $this->creationAuthor,
			'modifiedDate' => $this->modifiedDate,
			'modifiedAuthor' => $this->modifiedAuthor,
			'assignedTo' => $this->assignedTo,
			'stage' => $this->stage,
			'description' => $this->description,
			'dueDate' => $this->dueDate,
		];
	}
}
