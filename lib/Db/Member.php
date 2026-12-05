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
 * Participação de um usuário ou grupo numa obra (tabela `bimcde_members`). Encerrar a participação preenche `endedAt` em vez de apagar o registro (rastreabilidade, ISO 19650-5).
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getPrincipalType()
 * @method void setPrincipalType(string $principalType)
 * @method string getPrincipalId()
 * @method void setPrincipalId(string $principalId)
 * @method string getRole()
 * @method void setRole(string $role)
 * @method ?int getTeamId()
 * @method void setTeamId(?int $teamId)
 * @method int getAddedAt()
 * @method void setAddedAt(int $addedAt)
 * @method string getAddedBy()
 * @method void setAddedBy(string $addedBy)
 * @method ?int getEndedAt()
 * @method void setEndedAt(?int $endedAt)
 * @method ?string getEndedBy()
 * @method void setEndedBy(?string $endedBy)
 * @method ?string getEndReason()
 * @method void setEndReason(?string $endReason)
 */
class Member extends Entity implements JsonSerializable {
	public const PRINCIPAL_USER = 'user';
	public const PRINCIPAL_GROUP = 'group';

	protected int $projectId = 0;
	protected string $principalType = self::PRINCIPAL_USER;
	protected string $principalId = '';
	protected string $role = '';
	protected ?int $teamId = null;
	protected int $addedAt = 0;
	protected string $addedBy = '';
	protected ?int $endedAt = null;
	protected ?string $endedBy = null;
	protected ?string $endReason = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('principalType', Types::STRING);
		$this->addType('principalId', Types::STRING);
		$this->addType('role', Types::STRING);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('addedAt', Types::BIGINT);
		$this->addType('addedBy', Types::STRING);
		$this->addType('endedAt', Types::BIGINT);
		$this->addType('endedBy', Types::STRING);
		$this->addType('endReason', Types::TEXT);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('principalType');
		$this->markFieldUpdated('principalId');
		$this->markFieldUpdated('role');
		$this->markFieldUpdated('addedAt');
		$this->markFieldUpdated('addedBy');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'principalType' => $this->principalType,
			'principalId' => $this->principalId,
			'role' => $this->role,
			'teamId' => $this->teamId,
			'addedAt' => $this->addedAt,
			'addedBy' => $this->addedBy,
			'endedAt' => $this->endedAt,
			'endedBy' => $this->endedBy,
			'endReason' => $this->endReason,
		];
	}
}
