<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Db\CommentMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\Viewpoint;
use OCA\BimCde\Db\ViewpointMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Pontos de vista dos apontamentos (etapa 3.2): 3D no formato da BCF-API 3.0 ou marcação sobre PDF
 * (extensão do app). O corpo é validado e normalizado por `ViewpointValidator`; a imagem vai para o
 * `SnapshotStore` depois de conferida pelos bytes.
 */
class ViewpointService {
	public const MAX_PER_TOPIC = 30;

	public function __construct(
		private readonly ViewpointMapper $viewpoints,
		private readonly CommentMapper $comments,
		private readonly TopicService $topics,
		private readonly SnapshotStore $snapshots,
		private readonly BcfAccess $access,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function list(Project $project, string $uid, string $topicGuid): array {
		$this->access->policy($project, $uid);
		$this->topics->find($project, $topicGuid);
		return array_map(fn (Viewpoint $v): array => $this->present($uid, $v), $this->viewpoints->findByTopic($topicGuid));
	}

	/**
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function get(Project $project, string $uid, string $topicGuid, string $viewpointGuid): array {
		$this->access->policy($project, $uid);
		return $this->present($uid, $this->find($project, $topicGuid, $viewpointGuid));
	}

	/**
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function create(Project $project, string $uid, string $topicGuid, array $in): array {
		$policy = $this->access->policy($project, $uid);
		$this->topics->find($project, $topicGuid);
		if (!$policy->canCreate()) {
			throw new AccessDeniedException('Cannot create viewpoints');
		}
		if (count($this->viewpoints->findByTopic($topicGuid)) >= self::MAX_PER_TOPIC) {
			throw new ProjectException($this->l->t('This issue already has the maximum number of viewpoints.'), ProjectException::CONFLICT);
		}
		$guid = BcfDefaults::guid();
		if (isset($in['guid'])) {
			if (!is_string($in['guid']) || !BcfDefaults::isGuid($in['guid'])) {
				throw new ProjectException($this->l->t('Invalid GUID.'), ProjectException::INVALID);
			}
			$guid = $in['guid'];
		}
		$vp = new Viewpoint();
		$vp->setGuid($guid);
		$vp->setTopicGuid($topicGuid);
		$vp->setCreatedAt($this->access->now());
		$vp->setCreatedBy($uid);
		$snapshot = null;
		try {
			$kind = $in['kind'] ?? (isset($in['pdf_markup']) ? BcfDefaults::KIND_PDF : BcfDefaults::KIND_3D);
			if (!is_string($kind) || !in_array($kind, BcfDefaults::KINDS, true)) {
				throw new ODataException('Invalid kind');
			}
			$vp->setKind($kind);
			if ($kind === BcfDefaults::KIND_PDF) {
				$markup = ViewpointValidator::pdfMarkup($in['pdf_markup'] ?? null);
				if ($this->access->visibleFile($uid, $markup['file_id']) === null) {
					throw new ProjectException($this->l->t('File not found.'), ProjectException::INVALID);
				}
				ViewpointValidator::assertSize($markup);
				$vp->setPdfMarkup($markup);
			} else {
				$camera = ViewpointValidator::camera($in);
				$lines = isset($in['lines']) ? ViewpointValidator::lines($in['lines']) : null;
				$planes = isset($in['clipping_planes']) ? ViewpointValidator::clippingPlanes($in['clipping_planes']) : null;
				$components = isset($in['components']) ? ViewpointValidator::components($in['components']) : null;
				ViewpointValidator::assertSize([$camera, $lines, $planes, $components]);
				$vp->setCamera($camera === [] ? null : $camera);
				$vp->setLines($lines);
				$vp->setClippingPlanes($planes);
				$vp->setComponents($components);
			}
			if (isset($in['index'])) {
				if (!is_int($in['index']) || $in['index'] < 0 || $in['index'] > 1000000) {
					throw new ODataException('Invalid index');
				}
				$vp->setIndexNo($in['index']);
			}
			if (isset($in['snapshot'])) {
				$s = $in['snapshot'];
				if (!is_array($s) || !is_string($s['snapshot_data'] ?? null)) {
					throw new ODataException('Invalid snapshot');
				}
				$snapshot = SnapshotStore::decode($s['snapshot_data']);
			}
		} catch (ODataException $e) {
			throw new ProjectException($this->l->t('Invalid viewpoint: %s', [$e->getMessage()]), ProjectException::INVALID, $e);
		}
		// o nome da imagem vem do GUID: um GUID repetido não pode chegar a sobrescrever (e depois apagar) a imagem do original
		try {
			$this->viewpoints->findByGuid($guid);
			throw new ProjectException($this->l->t('A viewpoint with this GUID already exists.'), ProjectException::CONFLICT);
		} catch (DoesNotExistException) {
		}
		// a imagem vai antes da linha: se o insert falhar, a imagem é removida (nada fica órfão)
		if ($snapshot !== null) {
			$vp->setSnapshotPath($this->snapshots->save($guid, $snapshot[0], $snapshot[1]));
		}
		try {
			$vp = $this->viewpoints->insert($vp);
		} catch (\OCP\DB\Exception $e) {
			$this->snapshots->delete($vp->getSnapshotPath());
			throw new ProjectException($this->l->t('A viewpoint with this GUID already exists.'), ProjectException::CONFLICT, $e);
		} catch (\Throwable $e) {
			$this->snapshots->delete($vp->getSnapshotPath());
			throw $e;
		}
		$this->topics->event($project, $topicGuid, $uid, BcfDefaults::EVENT_VIEWPOINT, null, ['viewpoint_guid' => $guid, 'kind' => $vp->getKind()]);
		return BcfSerializer::viewpoint($vp);
	}

	/**
	 * @return array{0: string, 1: string} bytes e tipo MIME da imagem
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function snapshot(Project $project, string $uid, string $topicGuid, string $viewpointGuid): array {
		$this->access->policy($project, $uid);
		$vp = $this->find($project, $topicGuid, $viewpointGuid);
		$loaded = $vp->getSnapshotPath() === null || !$this->pdfVisible($uid, $vp) ? null : $this->snapshots->load($vp->getSnapshotPath());
		return $loaded ?? throw new ProjectException($this->l->t('Snapshot not found.'), ProjectException::NOT_FOUND);
	}

	/**
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function delete(Project $project, string $uid, string $topicGuid, string $viewpointGuid): void {
		$policy = $this->access->policy($project, $uid);
		$vp = $this->find($project, $topicGuid, $viewpointGuid);
		if (!$policy->canDeleteViewpoint($vp->getCreatedBy())) {
			throw new AccessDeniedException('Cannot delete this viewpoint');
		}
		$this->db->beginTransaction();
		try {
			foreach ($this->comments->findByTopic($topicGuid) as $c) {
				if ($c->getViewpointGuid() === $viewpointGuid) {
					$c->setViewpointGuid(null);
					$this->comments->update($c);
				}
			}
			$this->viewpoints->delete($vp);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->snapshots->delete($vp->getSnapshotPath());
		$this->topics->event($project, $topicGuid, $uid, BcfDefaults::EVENT_VIEWPOINT_DELETED, null, ['viewpoint_guid' => $viewpointGuid, 'kind' => $vp->getKind()]);
		if ($vp->getCreatedBy() !== $uid) {
			$this->audit->log($project->getId(), $uid, 'bcf.viewpoint_deleted', 'viewpoint', $viewpointGuid, ['topic' => $topicGuid, 'author' => $vp->getCreatedBy()]);
		}
	}

	/**
	 * Saída do ponto de vista; num PDF que o usuário não enxerga, nem o id do arquivo nem as marcações saem.
	 *
	 * @return array<string, mixed>
	 */
	private function present(string $uid, Viewpoint $v): array {
		$out = BcfSerializer::viewpoint($v);
		if (!$this->pdfVisible($uid, $v)) {
			// a imagem de uma marcação é um recorte do PDF: também não sai para quem não enxerga o arquivo
			$out['pdf_markup'] = ['file_id' => null, 'visible' => false];
			unset($out['snapshot']);
		}
		return $out;
	}

	/** Ponto de vista 3D, ou marcação de PDF que o usuário enxerga. */
	private function pdfVisible(string $uid, Viewpoint $v): bool {
		$markup = $v->getPdfMarkup();
		return $markup === null || !isset($markup['file_id']) || $this->access->visibleFile($uid, (int)$markup['file_id']) !== null;
	}

	/** @throws ProjectException NOT_FOUND */
	private function find(Project $project, string $topicGuid, string $viewpointGuid): Viewpoint {
		$this->topics->find($project, $topicGuid);
		try {
			$vp = BcfDefaults::isGuid($viewpointGuid) ? $this->viewpoints->findByGuid($viewpointGuid) : null;
		} catch (DoesNotExistException) {
			$vp = null;
		}
		if ($vp === null || $vp->getTopicGuid() !== $topicGuid) {
			throw new ProjectException($this->l->t('Viewpoint not found.'), ProjectException::NOT_FOUND);
		}
		return $vp;
	}
}
