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
 * Equipe de tarefa de uma obra (tabela `bimcde_teams`), com pasta WIP e grupo gerenciado próprios.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getCode()
 * @method void setCode(string $code)
 * @method string getName()
 * @method void setName(string $name)
 * @method ?string getOrganization()
 * @method void setOrganization(?string $organization)
 * @method ?string getDisciplineCode()
 * @method void setDisciplineCode(?string $disciplineCode)
 * @method ?int getWipFileid()
 * @method void setWipFileid(?int $wipFileid)
 * @method ?string getGroupId()
 * @method void setGroupId(?string $groupId)
 */
class Team extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected string $code = '';
	protected string $name = '';
	protected ?string $organization = null;
	protected ?string $disciplineCode = null;
	protected ?int $wipFileid = null;
	protected ?string $groupId = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('code', Types::STRING);
		$this->addType('name', Types::STRING);
		$this->addType('organization', Types::STRING);
		$this->addType('disciplineCode', Types::STRING);
		$this->addType('wipFileid', Types::BIGINT);
		$this->addType('groupId', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('code');
		$this->markFieldUpdated('name');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'code' => $this->code,
			'name' => $this->name,
			'organization' => $this->organization,
			'disciplineCode' => $this->disciplineCode,
			'wipFileid' => $this->wipFileid,
			'groupId' => $this->groupId,
		];
	}
}
