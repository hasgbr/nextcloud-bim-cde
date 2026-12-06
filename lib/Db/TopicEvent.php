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
 * Histórico de um apontamento. **Somente inserção** (`bimcde_topic_events`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method ?string getCommentGuid()
 * @method void setCommentGuid(?string $commentGuid)
 *
 * @method int getDate()
 * @method void setDate(int $date)
 *
 * @method string getAuthor()
 * @method void setAuthor(string $author)
 *
 * @method string getType()
 * @method void setType(string $type)
 *
 * @method ?array getValue()
 * @method void setValue(?array $value)
 */
class TopicEvent extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected string $topicGuid = '';
	protected ?string $commentGuid = null;
	protected int $date = 0;
	protected string $author = '';
	protected string $type = '';
	protected ?array $value = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('topicGuid', Types::STRING);
		$this->addType('commentGuid', Types::STRING);
		$this->addType('date', Types::BIGINT);
		$this->addType('author', Types::STRING);
		$this->addType('type', Types::STRING);
		$this->addType('value', Types::JSON);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('topicGuid');
		$this->markFieldUpdated('date');
		$this->markFieldUpdated('author');
		$this->markFieldUpdated('type');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'topicGuid' => $this->topicGuid,
			'commentGuid' => $this->commentGuid,
			'date' => $this->date,
			'author' => $this->author,
			'type' => $this->type,
			'value' => $this->value,
		];
	}
}
