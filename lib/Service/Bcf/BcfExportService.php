<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Bcf\Export\BcfXml;
use OCA\BimCde\Bcf\Export\BcfZipWriter;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AuditService;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUserManager;
use Throwable;

/**
 * Exporta os apontamentos de uma obra como `.bcfzip` (etapa 3.6).
 *
 * Quem pode ver apontamentos pode exportá-los, e só leva o que o próprio usuário já enxerga (os
 * mesmos serviços da API, com o mesmo filtro OData). Os autores saem pelo **e-mail** da conta (ou o
 * uid, se não houver), que é o que a BCF espera e o que a importação usa para reencontrá-los.
 */
class BcfExportService {
	/** Teto de apontamentos por exportação (o resto exige filtrar). */
	public const MAX_TOPICS = 5000;

	public function __construct(
		private readonly TopicService $topics,
		private readonly CommentService $comments,
		private readonly ViewpointService $viewpoints,
		private readonly BcfAccess $access,
		private readonly BcfZipWriter $writer,
		private readonly AuditService $audit,
		private readonly ITempManager $tempManager,
		private readonly IUserManager $users,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @param ?string $filter `$filter` OData (o mesmo da lista)
	 * @return array{path: string, name: string, count: int} arquivo temporário (apagado no fim da requisição), nome sugerido e quantidade
	 * @throws AccessDeniedException
	 * @throws ProjectException versão inválida, filtro inválido ou apontamentos demais
	 */
	public function export(Project $project, string $uid, string $version, ?string $filter): array {
		$this->access->policy($project, $uid);
		if (!in_array($version, BcfXml::versions(), true)) {
			throw new ProjectException($this->l->t('Unsupported BCF version. Use 3.0 or 2.1.'), ProjectException::INVALID);
		}
		$topics = [];
		$pageSize = ODataQuery::MAX_TOP;
		for ($skip = 0;; $skip += $pageSize) {
			$page = $this->topics->list($project, $uid, ['filter' => $filter, 'orderby' => 'creation_date asc', 'top' => (string)$pageSize, 'skip' => (string)$skip], false);
			array_push($topics, ...$page);
			if (count($page) < $pageSize) {
				break;
			}
			if (count($topics) >= self::MAX_TOPICS) {
				throw new ProjectException($this->l->t('Too many issues to export at once (limit %d). Narrow the filter.', [self::MAX_TOPICS]), ProjectException::INVALID);
			}
		}

		$entries = [];
		foreach ($topics as $summary) {
			$guid = (string)$summary['guid'];
			$vps = [];
			foreach ($this->viewpoints->list($project, $uid, $guid) as $vp) {
				if (isset($vp['snapshot'])) {
					try {
						[$bytes, $mime] = $this->viewpoints->snapshot($project, $uid, $guid, (string)$vp['guid']);
						$tmp = $this->tempManager->getTemporaryFile('.img');
						if ($tmp !== false && file_put_contents($tmp, $bytes) !== false) {
							$vp['snapshot_path'] = $tmp;
							$vp['snapshot_type'] = $mime === 'image/png' ? 'png' : 'jpg';
						}
					} catch (ProjectException) {
						// imagem sumida: o ponto de vista sai sem ela
					}
				}
				$vps[] = $vp;
			}
			$topic = $this->topics->get($project, $uid, $guid, false);
			// a referência guarda só o id do arquivo: no .bcfzip ela leva o nome, que vale em qualquer servidor
			foreach ($topic['document_references'] as $i => $ref) {
				if (($ref['description'] ?? null) === null && ($ref['file_id'] ?? null) !== null) {
					$topic['document_references'][$i]['description'] = $this->access->visibleFile($uid, (int)$ref['file_id'])?->getName();
				}
			}
			$entries[] = [
				'topic' => $topic,
				'comments' => $this->comments->list($project, $uid, $guid, false),
				'viewpoints' => $vps,
			];
		}

		$cache = [];
		$author = function (string $u) use (&$cache): string {
			if (!isset($cache[$u])) {
				$email = $this->users->get($u)?->getEMailAddress();
				$cache[$u] = ($email !== null && $email !== '') ? $email : $u;
			}
			return $cache[$u];
		};
		$path = $this->tempManager->getTemporaryFile('.bcfzip');
		if ($path === false) {
			throw new ProjectException($this->l->t('Could not prepare the export file.'), ProjectException::INVALID);
		}
		try {
			$this->writer->write($path, $version, [
				'code' => $project->getCode(),
				'name' => $project->getName(),
				'lists' => $this->access->extensions($project),
				'topics' => $entries,
			], $author);
		} catch (Throwable $e) {
			throw new ProjectException($this->l->t('Could not create the export file.'), ProjectException::INVALID, $e);
		}
		$this->audit->log($project->getId(), $uid, 'bcf.exported', 'project', (string)$project->getId(), ['version' => $version, 'topics' => count($entries)]);
		return ['path' => $path, 'name' => $project->getCode() . '-issues-' . $version . '.bcfzip', 'count' => count($entries)];
	}
}
