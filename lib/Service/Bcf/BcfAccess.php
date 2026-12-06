<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectExtension;
use OCA\BimCde\Db\ProjectExtensionMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;

/**
 * Ponto único de autorização e de listas permitidas dos apontamentos (etapa 3.2): monta a
 * `BcfPolicy` do usuário na obra, lê as listas da obra (as padrão, se ela não tem as próprias) e
 * confere se um arquivo é visível ao usuário.
 */
class BcfAccess {
	/** @var array<int, array<string, list<string>>> */
	private array $extensionsCache = [];

	public function __construct(
		private readonly ProjectAccessService $access,
		private readonly ProjectExtensionMapper $extensions,
		private readonly AuditService $audit,
		private readonly IRootFolder $rootFolder,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
	) {
	}

	/** @throws AccessDeniedException se o usuário não pode ver apontamentos desta obra */
	public function policy(Project $project, string $uid): BcfPolicy {
		$policy = new BcfPolicy($uid, $this->access->getRoles($uid, $project->getId()), $project->getStatus() !== Project::STATUS_ACTIVE);
		if (!$policy->canView()) {
			throw new AccessDeniedException('No access to the issues of this project');
		}
		return $policy;
	}

	/** @return list<Role> */
	public function roles(Project $project, string $uid): array {
		return $this->access->getRoles($uid, $project->getId());
	}

	/** Participante ativo, com papel que enxerga apontamentos (pode ser responsável). */
	public function isAssignable(Project $project, string $uid): bool {
		return (new BcfPolicy($uid, $this->access->getRoles($uid, $project->getId())))->canView();
	}

	/** @return array<string, list<string>> listas permitidas da obra */
	public function extensions(Project $project): array {
		if (isset($this->extensionsCache[$project->getId()])) {
			return $this->extensionsCache[$project->getId()];
		}
		$lists = BcfDefaults::extensions();
		try {
			foreach ($this->extensions->findByProject($project->getId())->getData() as $key => $values) {
				if (isset($lists[$key]) && is_array($values)) {
					$lists[$key] = array_values(array_filter($values, 'is_string'));
				}
			}
		} catch (DoesNotExistException) {
		}
		return $this->extensionsCache[$project->getId()] = $lists;
	}

	/**
	 * Troca as listas da obra. Só `admin` (conferido pelo chamador). Tipo e situação não podem ficar
	 * vazios; a interface mostra o código cru de um valor que saiu da lista. A troca é auditada
	 * (`bcf.extensions_changed`, com as listas antes e depois).
	 *
	 * @param array<mixed> $in
	 * @return array<string, list<string>>
	 * @throws ProjectException
	 */
	public function saveExtensions(Project $project, array $in, string $uid): array {
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('This project is closed.'), ProjectException::CONFLICT);
		}
		$before = $this->extensions($project);
		$data = [];
		foreach (['topic_type', 'topic_status', 'priority', 'topic_label', 'stage'] as $key) {
			if (!array_key_exists($key, $in)) {
				continue;
			}
			$list = $in[$key];
			if (!is_array($list) || !array_is_list($list) || count($list) > 100) {
				throw new ProjectException($this->l->t('Invalid list "%s".', [$key]), ProjectException::INVALID);
			}
			$clean = [];
			foreach ($list as $v) {
				// os três primeiros vão para colunas de 32 caracteres; etapa e rótulo, 64
				$max = in_array($key, ['topic_type', 'topic_status', 'priority'], true) ? 32 : 64;
				if (!is_string($v) || $v !== trim($v) || preg_match('/^[\p{L}\p{N}_ .-]{1,' . $max . '}$/u', $v) !== 1) {
					throw new ProjectException($this->l->t('Invalid value in list "%s".', [$key]), ProjectException::INVALID);
				}
				$clean[] = $v;
			}
			$clean = array_values(array_unique($clean));
			if (in_array($key, ['topic_type', 'topic_status'], true) && $clean === []) {
				throw new ProjectException($this->l->t('The list "%s" cannot be empty.', [$key]), ProjectException::INVALID);
			}
			$data[$key] = $clean;
		}
		try {
			$row = $this->extensions->findByProject($project->getId());
			$row->setData($data + $row->getData());
			$this->extensions->update($row);
		} catch (DoesNotExistException) {
			$row = new ProjectExtension();
			$row->setProjectId($project->getId());
			$row->setData($data);
			$this->extensions->insert($row);
		}
		unset($this->extensionsCache[$project->getId()]);
		$after = $this->extensions($project);
		$this->audit->log($project->getId(), $uid, 'bcf.extensions_changed', 'project', (string)$project->getId(), ['before' => $before, 'after' => $after]);
		return $after;
	}

	/** O arquivo, se o usuário o enxerga com leitura; senão null (nunca confiar no `fileId` do cliente). */
	public function visibleFile(string $uid, int $fileId): ?File {
		$node = $this->rootFolder->getUserFolder($uid)->getFirstNodeById($fileId);
		return $node instanceof File && ($node->getPermissions() & \OCP\Constants::PERMISSION_READ) !== 0 ? $node : null;
	}

	public function now(): int {
		return $this->time->getTime();
	}
}
