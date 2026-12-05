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
 * Obra (tabela `bimcde_projects`). Os arquivos ficam na conta de serviço (`ownerUid`), em `rootPath`.
 *
 * @method string getCode()
 * @method void setCode(string $code)
 * @method string getName()
 * @method void setName(string $name)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getMode()
 * @method void setMode(string $mode)
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $ownerUid)
 * @method ?int getRootFileid()
 * @method void setRootFileid(?int $rootFileid)
 * @method ?string getRootPath()
 * @method void setRootPath(?string $rootPath)
 * @method ?int getWipFileid()
 * @method void setWipFileid(?int $wipFileid)
 * @method ?array getTemplate()
 * @method void setTemplate(?array $template)
 * @method ?array getSettings()
 * @method void setSettings(?array $settings)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 */
class Project extends Entity implements JsonSerializable {
	public const STATUS_ACTIVE = 'active';
	public const STATUS_CLOSED = 'closed';
	/** estrutura ISO criada pelo app (camada 1) */
	public const MODE_ISO = 'iso';
	/** pasta legada registrada sem mover arquivos (camada 2, ADR-001) */
	public const MODE_LEGACY = 'legacy';

	protected string $code = '';
	protected string $name = '';
	protected ?string $description = null;
	protected string $status = self::STATUS_ACTIVE;
	protected string $mode = self::MODE_ISO;
	protected string $ownerUid = '';
	protected ?int $rootFileid = null;
	protected ?string $rootPath = null;
	protected ?int $wipFileid = null;
	protected ?array $template = null;
	protected ?array $settings = null;
	protected int $createdAt = 0;
	protected string $createdBy = '';

	public function __construct() {
		$this->addType('code', Types::STRING);
		$this->addType('name', Types::STRING);
		$this->addType('description', Types::TEXT);
		$this->addType('status', Types::STRING);
		$this->addType('mode', Types::STRING);
		$this->addType('ownerUid', Types::STRING);
		$this->addType('rootFileid', Types::BIGINT);
		$this->addType('rootPath', Types::STRING);
		$this->addType('wipFileid', Types::BIGINT);
		$this->addType('template', Types::JSON);
		$this->addType('settings', Types::JSON);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('createdBy', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial (ex.: principalType = 'user') não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('code');
		$this->markFieldUpdated('name');
		$this->markFieldUpdated('status');
		$this->markFieldUpdated('mode');
		$this->markFieldUpdated('ownerUid');
		$this->markFieldUpdated('createdAt');
		$this->markFieldUpdated('createdBy');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'code' => $this->code,
			'name' => $this->name,
			'description' => $this->description,
			'status' => $this->status,
			'mode' => $this->mode,
			'ownerUid' => $this->ownerUid,
			'rootFileid' => $this->rootFileid,
			'rootPath' => $this->rootPath,
			'wipFileid' => $this->wipFileid,
			'template' => $this->template,
			'settings' => $this->settings,
			'createdAt' => $this->createdAt,
			'createdBy' => $this->createdBy,
		];
	}
}
