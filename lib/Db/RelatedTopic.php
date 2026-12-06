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
 * Ligação entre dois apontamentos (`bimcde_related_topics`).
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method string getRelatedGuid()
 * @method void setRelatedGuid(string $relatedGuid)
 */
class RelatedTopic extends Entity implements JsonSerializable {
	protected string $topicGuid = '';
	protected string $relatedGuid = '';

	public function __construct() {
		$this->addType('topicGuid', Types::STRING);
		$this->addType('relatedGuid', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('topicGuid');
		$this->markFieldUpdated('relatedGuid');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'topicGuid' => $this->topicGuid,
			'relatedGuid' => $this->relatedGuid,
		];
	}
}
