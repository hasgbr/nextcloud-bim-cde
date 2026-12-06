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
 * Item da tabela de classificação de uma obra (`bimcde_classifications`).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getCode()
 * @method void setCode(string $code)
 * @method string getDescription()
 * @method void setDescription(string $description)
 */
class Classification extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected string $code = '';
	protected string $description = '';

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('code', Types::STRING);
		$this->addType('description', Types::STRING);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('code');
		$this->markFieldUpdated('description');
	}

	/** @return array{code: string, description: string} */
	#[\Override]
	public function jsonSerialize(): array {
		return ['code' => $this->code, 'description' => $this->description];
	}
}
