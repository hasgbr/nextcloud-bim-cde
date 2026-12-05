<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCP\Files\Node;
use OCP\Share\IShare;

/**
 * "Obra sensível" (ISO 19650-5, ISO-16): a obra marcada não pode ter links públicos, e-mail nem
 * compartilhamento federado em nenhum caminho dentro da pasta dela. Só compartilhamentos com
 * usuários e grupos do próprio servidor continuam possíveis (é o que o app usa por dentro).
 *
 * O flag fica em `settings['sensitive']` da obra. A checagem é por **id do arquivo**, não por
 * texto de caminho: resolve o item a partir da pasta da obra, então vale também para reshares
 * feitos por quem enxerga o item por uma montagem.
 */
class SensitiveProjectService {
	/** Tipos de compartilhamento liberados mesmo numa obra sensível (internos ao servidor). */
	private const ALLOWED_TYPES = [IShare::TYPE_USER, IShare::TYPE_GROUP];

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly StructureBuilder $builder,
		private readonly AuditService $audit,
	) {
	}

	/** Se a obra está marcada como sensível. */
	public function isSensitive(Project $project): bool {
		$settings = $project->getSettings();
		return is_array($settings) && ($settings['sensitive'] ?? false) === true;
	}

	/** Liga ou desliga o flag, com auditoria. Devolve a obra atualizada. */
	public function setSensitive(Project $project, bool $sensitive, string $actor): Project {
		if ($this->isSensitive($project) === $sensitive) {
			return $project;
		}
		$settings = $project->getSettings() ?? [];
		$settings['sensitive'] = $sensitive;
		$project->setSettings($settings);
		$project = $this->projects->update($project);
		$this->audit->log($project->getId(), $actor, $sensitive ? 'project.sensitive_enabled' : 'project.sensitive_disabled', 'project', (string)$project->getId());
		return $project;
	}

	/** Se o tipo de compartilhamento sai do servidor ou é anônimo (link, e-mail, federado, sala...). */
	public function isExternalType(int $type): bool {
		return !in_array($type, self::ALLOWED_TYPES, true);
	}

	/**
	 * Obra sensível que contém o item, ou null.
	 *
	 * @throws \Throwable se a pasta de uma obra sensível não puder ser resolvida (o chamador bloqueia)
	 */
	public function sensitiveProjectOf(Node $node): ?Project {
		foreach ($this->projects->findAll() as $project) {
			if (!$this->isSensitive($project)) {
				continue;
			}
			$root = $this->builder->projectRoot($project);
			if ($root->getId() === $node->getId() || $root->getFirstNodeById($node->getId()) !== null) {
				return $project;
			}
		}
		return null;
	}

	/** Registra na auditoria uma tentativa bloqueada. */
	public function auditBlocked(Project $project, ?string $actor, int $type, int $fileId): void {
		$this->audit->log($project->getId(), $actor, 'share.blocked_sensitive', 'file', (string)$fileId, ['share_type' => $type]);
	}
}
