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
 * Arquivo (modelo) vinculado a um apontamento (`bimcde_topic_files`).
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 *
 * @method ?string getIfcProject()
 * @method void setIfcProject(?string $ifcProject)
 *
 * @method ?string getFilename()
 * @method void setFilename(?string $filename)
 *
 * @method ?int getDate()
 * @method void setDate(?int $date)
 *
 * @method ?string getReference()
 * @method void setReference(?string $reference)
 */
class TopicFile extends Entity implements JsonSerializable {
	protected string $topicGuid = '';
	protected ?int $fileId = null;
	protected ?string $ifcProject = null;
	protected ?string $filename = null;
	protected ?int $date = null;
	protected ?string $reference = null;

	public function __construct() {
		$this->addType('topicGuid', Types::STRING);
		$this->addType('fileId', Types::BIGINT);
		$this->addType('ifcProject', Types::STRING);
		$this->addType('filename', Types::STRING);
		$this->addType('date', Types::BIGINT);
		$this->addType('reference', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('topicGuid');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'topicGuid' => $this->topicGuid,
			'fileId' => $this->fileId,
			'ifcProject' => $this->ifcProject,
			'filename' => $this->filename,
			'date' => $this->date,
			'reference' => $this->reference,
		];
	}
}
