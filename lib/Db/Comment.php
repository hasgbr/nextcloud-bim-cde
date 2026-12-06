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
 * Comentário de um apontamento (`bimcde_comments`).
 *
 * @method string getGuid()
 * @method void setGuid(string $guid)
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method int getDate()
 * @method void setDate(int $date)
 *
 * @method string getAuthor()
 * @method void setAuthor(string $author)
 *
 * @method string getComment()
 * @method void setComment(string $comment)
 *
 * @method ?string getViewpointGuid()
 * @method void setViewpointGuid(?string $viewpointGuid)
 *
 * @method ?int getModifiedDate()
 * @method void setModifiedDate(?int $modifiedDate)
 *
 * @method ?string getModifiedAuthor()
 * @method void setModifiedAuthor(?string $modifiedAuthor)
 */
class Comment extends Entity implements JsonSerializable {
	protected string $guid = '';
	protected string $topicGuid = '';
	protected int $date = 0;
	protected string $author = '';
	protected string $comment = '';
	protected ?string $viewpointGuid = null;
	protected ?int $modifiedDate = null;
	protected ?string $modifiedAuthor = null;

	public function __construct() {
		$this->addType('guid', Types::STRING);
		$this->addType('topicGuid', Types::STRING);
		$this->addType('date', Types::BIGINT);
		$this->addType('author', Types::STRING);
		$this->addType('comment', Types::TEXT);
		$this->addType('viewpointGuid', Types::STRING);
		$this->addType('modifiedDate', Types::BIGINT);
		$this->addType('modifiedAuthor', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('guid');
		$this->markFieldUpdated('topicGuid');
		$this->markFieldUpdated('date');
		$this->markFieldUpdated('author');
		$this->markFieldUpdated('comment');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'guid' => $this->guid,
			'topicGuid' => $this->topicGuid,
			'date' => $this->date,
			'author' => $this->author,
			'comment' => $this->comment,
			'viewpointGuid' => $this->viewpointGuid,
			'modifiedDate' => $this->modifiedDate,
			'modifiedAuthor' => $this->modifiedAuthor,
		];
	}
}
