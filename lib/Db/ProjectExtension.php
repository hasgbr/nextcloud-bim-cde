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
 * Listas permitidas de uma obra (tipos, status, prioridades, rótulos, etapas) (`bimcde_proj_extensions`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 *
 * @method array getData()
 * @method void setData(array $data)
 */
class ProjectExtension extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected array $data = [];

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('data', Types::JSON);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('data');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'data' => $this->data,
		];
	}
}
