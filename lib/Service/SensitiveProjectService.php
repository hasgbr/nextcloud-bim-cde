<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;

/**
 * "Obra sensível" (ISO 19650-5, ISO-16): a obra marcada não pode ter links públicos, e-mail nem
 * compartilhamento federado em nenhum caminho dentro da pasta dela. Só compartilhamentos com
 * usuários e grupos do próprio servidor continuam possíveis (é o que o app usa por dentro).
 * A recusa é feita por `SensitiveShareListener`.
 *
 * O flag fica em `settings['sensitive']` da obra. A checagem é por **id do arquivo**, não por
 * texto de caminho: resolve o item a partir da pasta da obra, então vale também para reshares
 * feitos por quem enxerga o item por uma montagem.
 */
class SensitiveProjectService {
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

	/**
	 * Obra sensível que contém o item (ou que está dentro dele, como compartilhar a pasta `CDE`
	 * inteira), ou null. Decide pelo id do arquivo, igual em todas as montagens.
	 *
	 * @throws \Throwable se a pasta de uma obra sensível não puder ser resolvida (o chamador bloqueia)
	 */
	public function sensitiveProjectOf(int $fileId): ?Project {
		foreach ($this->projects->findAll() as $project) {
			if (!$this->isSensitive($project)) {
				continue;
			}
			$root = $this->builder->projectRoot($project);
			if ($root->getId() === $fileId || $root->getFirstNodeById($fileId) !== null) {
				return $project;
			}
			// o item é um ancestral da pasta da obra
			for ($parent = $root->getParent(); $parent->getPath() !== '/' && $parent->getPath() !== ''; $parent = $parent->getParent()) {
				if ($parent->getId() === $fileId) {
					return $project;
				}
			}
		}
		return null;
	}

	/** Registra na auditoria uma tentativa bloqueada. */
	public function auditBlocked(Project $project, ?string $actor, int $fileId): void {
		$this->audit->log($project->getId(), $actor, 'share.blocked_sensitive', 'file', (string)$fileId);
	}
}
