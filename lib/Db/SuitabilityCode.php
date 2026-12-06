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
 * Código de adequação próprio da obra (tabela `bimcde_suitability_codes`); os padrão vivem em `SuitabilityCatalog`.
 *
 * @method int getProjectId()
 * @method void setProjectId(int $projectId)
 * @method string getCode()
 * @method void setCode(string $code)
 * @method string getState()
 * @method void setState(string $state)
 * @method ?string getLabelPt()
 * @method void setLabelPt(?string $labelPt)
 * @method ?string getLabelEn()
 * @method void setLabelEn(?string $labelEn)
 */
class SuitabilityCode extends Entity implements JsonSerializable {
	protected int $projectId = 0;
	protected string $code = '';
	protected string $state = '';
	protected ?string $labelPt = null;
	protected ?string $labelEn = null;

	public function __construct() {
		$this->addType('projectId', Types::BIGINT);
		$this->addType('code', Types::STRING);
		$this->addType('state', Types::STRING);
		$this->addType('labelPt', Types::STRING);
		$this->addType('labelEn', Types::STRING);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('projectId');
		$this->markFieldUpdated('code');
		$this->markFieldUpdated('state');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'projectId' => $this->projectId,
			'code' => $this->code,
			'state' => $this->state,
			'labelPt' => $this->labelPt,
			'labelEn' => $this->labelEn,
		];
	}
}
