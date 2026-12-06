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
 * Ponto de vista de um apontamento, 3D (BCF) ou PDF (extensão do app) (`bimcde_viewpoints`).
 *
 * @method string getGuid()
 * @method void setGuid(string $guid)
 *
 * @method string getTopicGuid()
 * @method void setTopicGuid(string $topicGuid)
 *
 * @method ?int getIndexNo()
 * @method void setIndexNo(?int $indexNo)
 *
 * @method string getKind()
 * @method void setKind(string $kind)
 *
 * @method ?array getCamera()
 * @method void setCamera(?array $camera)
 *
 * @method ?array getLines()
 * @method void setLines(?array $lines)
 *
 * @method ?array getClippingPlanes()
 * @method void setClippingPlanes(?array $clippingPlanes)
 *
 * @method ?array getComponents()
 * @method void setComponents(?array $components)
 *
 * @method ?array getPdfMarkup()
 * @method void setPdfMarkup(?array $pdfMarkup)
 *
 * @method ?string getSnapshotPath()
 * @method void setSnapshotPath(?string $snapshotPath)
 *
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 *
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 */
class Viewpoint extends Entity implements JsonSerializable {
	protected string $guid = '';
	protected string $topicGuid = '';
	protected ?int $indexNo = null;
	protected string $kind = '';
	protected ?array $camera = null;
	protected ?array $lines = null;
	protected ?array $clippingPlanes = null;
	protected ?array $components = null;
	protected ?array $pdfMarkup = null;
	protected ?string $snapshotPath = null;
	protected int $createdAt = 0;
	protected string $createdBy = '';

	public function __construct() {
		$this->addType('guid', Types::STRING);
		$this->addType('topicGuid', Types::STRING);
		$this->addType('indexNo', Types::INTEGER);
		$this->addType('kind', Types::STRING);
		$this->addType('camera', Types::JSON);
		$this->addType('lines', Types::JSON);
		$this->addType('clippingPlanes', Types::JSON);
		$this->addType('components', Types::JSON);
		$this->addType('pdfMarkup', Types::JSON);
		$this->addType('snapshotPath', Types::STRING);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('createdBy', Types::STRING);
		// O setter do Entity ignora valores iguais ao atual: sem isto, um campo que fica no valor
		// inicial não entraria no INSERT. O fromRow() zera a marcação.
		$this->markFieldUpdated('guid');
		$this->markFieldUpdated('topicGuid');
		$this->markFieldUpdated('kind');
		$this->markFieldUpdated('createdAt');
		$this->markFieldUpdated('createdBy');
	}

	/** @return array<string, mixed> */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'guid' => $this->guid,
			'topicGuid' => $this->topicGuid,
			'indexNo' => $this->indexNo,
			'kind' => $this->kind,
			'camera' => $this->camera,
			'lines' => $this->lines,
			'clippingPlanes' => $this->clippingPlanes,
			'components' => $this->components,
			'pdfMarkup' => $this->pdfMarkup,
			'snapshotPath' => $this->snapshotPath,
			'createdAt' => $this->createdAt,
			'createdBy' => $this->createdBy,
		];
	}
}
