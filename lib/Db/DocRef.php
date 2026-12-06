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
 * Referência de documento de um apontamento (arquivo do Nextcloud ou URL) (`bimcde_doc_refs`).
 *
 * @method string getGuid()
 * @method void setGuid(string $guid)
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 *
 * @method ?string getUrl()
 * @method void setUrl(?string $url)
 *
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 */
class DocRef extends Entity implements JsonSerializable {
	protected string $guid = '';
	protected string $topicGuid = '';
	protected ?int $fileId = null;
	protected ?string $url = null;
	protected ?string $description = null;

	public function __construct() {
		$this->addType('guid', Types::STRING);
		$this->addType('topicGuid', Types::STRING);
		$this->addType('fileId', Types::BIGINT);
		$this->addType('url', Types::STRING);
		$this->addType('description', Types::TEXT);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('guid');
		$this->markFieldUpdated('topicGuid');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'guid' => $this->guid,
			'topicGuid' => $this->topicGuid,
			'fileId' => $this->fileId,
			'url' => $this->url,
			'description' => $this->description,
		];
	}
}
