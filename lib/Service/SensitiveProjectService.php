<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;
use Throwable;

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
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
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
	 * Uma obra sensível cuja pasta não existe mais não tem o que proteger: o erro é registrado
	 * no log e só ela é ignorada (o setup check avisa), sem bloquear os demais compartilhamentos.
	 *
	 * @throws Throwable se a lista de obras não puder ser lida (o chamador bloqueia)
	 */
	public function sensitiveProjectOf(int $fileId): ?Project {
		foreach ($this->projects->findAll() as $project) {
			if (!$this->isSensitive($project)) {
				continue;
			}
			try {
				$root = $this->resolveRoot($project);
				if ($root->getId() === $fileId || $root->getFirstNodeById($fileId) !== null) {
					return $project;
				}
				// o item é um ancestral da pasta da obra
				for ($parent = $root->getParent(); $parent->getPath() !== '/' && $parent->getPath() !== ''; $parent = $parent->getParent()) {
					if ($parent->getId() === $fileId) {
						return $project;
					}
				}
			} catch (Throwable $e) {
				$this->logger->error('bimcde: a pasta da obra sensível ' . $project->getCode() . ' não pôde ser resolvida', ['app' => 'bimcde', 'exception' => $e]);
			}
		}
		return null;
	}

	/** Códigos das obras sensíveis cuja pasta não pode ser resolvida (para o setup check). */
	/** @return list<string> */
	public function unresolvable(): array {
		$bad = [];
		foreach ($this->projects->findAll() as $project) {
			if ($this->isSensitive($project)) {
				try {
					$this->resolveRoot($project);
				} catch (Throwable) {
					$bad[] = $project->getCode();
				}
			}
		}
		return $bad;
	}

	/** Pasta da obra, achada pelo id guardado (resiste a renomear/mover) ou, sem ele, pelo caminho. */
	private function resolveRoot(Project $project): Folder {
		$id = $project->getRootFileid();
		if ($id !== null) {
			$node = $this->rootFolder->getUserFolder($project->getOwnerUid())->getFirstNodeById($id);
			if ($node instanceof Folder) {
				return $node;
			}
		}
		return $this->builder->projectRoot($project);
	}

	/** Registra na auditoria uma tentativa bloqueada. */
	public function auditBlocked(Project $project, ?string $actor, int $fileId): void {
		$this->audit->log($project->getId(), $actor, 'share.blocked_sensitive', 'file', (string)$fileId);
	}
}
