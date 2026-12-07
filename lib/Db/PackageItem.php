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
 * Item de um pacote: a revisão compartilhada de um contêiner, congelada no envio do pacote.
 *
 * @method int getPackageId()
 * @method void setPackageId(int $v)
 * @method int getContainerId()
 * @method void setContainerId(int $v)
 * @method int getTeamId()
 * @method void setTeamId(int $v)
 * @method ?int getRevNumber()
 * @method void setRevNumber(?int $v)
 * @method ?int getFileid()
 * @method void setFileid(?int $v)
 * @method ?string getSha256()
 * @method void setSha256(?string $v)
 * @method ?int getSize()
 * @method void setSize(?int $v)
 * @method string getExt()
 * @method void setExt(string $v)
 * @method ?int getPublishedRev()
 * @method void setPublishedRev(?int $v)
 * @method ?int getPublishedFileid()
 * @method void setPublishedFileid(?int $v)
 * @method ?int getOpenContainer()
 * @method void setOpenContainer(?int $v)
 */
class PackageItem extends Entity implements JsonSerializable {
	protected int $packageId = 0;
	protected int $containerId = 0;
	protected int $teamId = 0;
	protected ?int $revNumber = null;
	protected ?int $fileid = null;
	protected ?string $sha256 = null;
	protected ?int $size = null;
	protected string $ext = '';
	protected ?int $publishedRev = null;
	protected ?int $publishedFileid = null;
	protected ?int $openContainer = null;

	public function __construct() {
		$this->addType('packageId', Types::BIGINT);
		$this->addType('containerId', Types::BIGINT);
		$this->addType('teamId', Types::BIGINT);
		$this->addType('revNumber', Types::INTEGER);
		$this->addType('fileid', Types::BIGINT);
		$this->addType('sha256', Types::STRING);
		$this->addType('size', Types::BIGINT);
		$this->addType('ext', Types::STRING);
		$this->addType('publishedRev', Types::INTEGER);
		$this->addType('publishedFileid', Types::BIGINT);
		$this->addType('openContainer', Types::BIGINT);
		// o setter ignora valores iguais ao inicial; sem isto um campo no valor padrão não entraria no INSERT
		$this->markFieldUpdated('packageId');
		$this->markFieldUpdated('containerId');
		$this->markFieldUpdated('teamId');
		$this->markFieldUpdated('ext');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'packageId' => $this->packageId,
			'containerId' => $this->containerId,
			'teamId' => $this->teamId,
			'revNumber' => $this->revNumber,
			'fileid' => $this->fileid,
			'sha256' => $this->sha256,
			'size' => $this->size,
			'ext' => $this->ext,
			'publishedRev' => $this->publishedRev,
			'publishedFileid' => $this->publishedFileid,
			'openContainer' => $this->openContainer,
		];
	}
}
