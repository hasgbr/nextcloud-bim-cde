<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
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
	/** Chave do app config com os ids das obras que registram leituras. */
	public const AUDITED_KEY = 'audit_reads_projects';

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly StructureBuilder $builder,
		private readonly AuditService $audit,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
		private readonly IAppConfig $appConfig,
		private readonly IL10N $l,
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
		if (!$sensitive) {
			// sem o modo sensível não há auditoria de leituras (ela só existe em obra sensível)
			$settings['audit_reads'] = false;
		}
		$project->setSettings($settings);
		$project = $this->projects->update($project);
		$this->audit->log($project->getId(), $actor, $sensitive ? 'project.sensitive_enabled' : 'project.sensitive_disabled', 'project', (string)$project->getId());
		$this->syncAuditedList($project);
		return $project;
	}

	/** Se a obra é sensível **e** registra as leituras de arquivos na auditoria. */
	public function isAuditingReads(Project $project): bool {
		$settings = $project->getSettings();
		return $this->isSensitive($project) && is_array($settings) && ($settings['audit_reads'] ?? false) === true;
	}

	/**
	 * Liga ou desliga a auditoria de leituras (`file.read`) numa obra sensível. Custo: cada leitura de arquivo da
	 * obra, por qualquer canal (web, WebDAV, sincronização, visualizador), vira um registro (no máximo um por
	 * usuário e arquivo a cada 10 minutos).
	 *
	 * @throws ProjectException CONFLICT se a obra não é sensível
	 */
	public function setAuditReads(Project $project, bool $on, string $actor): Project {
		if ($on && !$this->isSensitive($project)) {
			throw new ProjectException($this->l->t('Read auditing is only available for sensitive projects.'), ProjectException::CONFLICT);
		}
		if ($this->isAuditingReads($project) === $on) {
			return $project;
		}
		$settings = $project->getSettings() ?? [];
		$settings['audit_reads'] = $on;
		$project->setSettings($settings);
		$project = $this->projects->update($project);
		$this->audit->log($project->getId(), $actor, $on ? 'project.audit_reads_enabled' : 'project.audit_reads_disabled', 'project', (string)$project->getId());
		$this->syncAuditedList($project);
		return $project;
	}

	/**
	 * A obra sensível com auditoria de leituras que contém o arquivo, ou null. Só olha as obras da lista curta
	 * `audit_reads_projects` (em memória, sem consulta ao banco quando está vazia): este é o caminho quente de
	 * toda leitura de arquivo do servidor.
	 */
	public function auditedProjectOf(int $fileId): ?Project {
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::AUDITED_KEY, []) as $id) {
			try {
				$project = $this->projects->find((int)$id);
				if ($this->isAuditingReads($project) && $this->resolveRoot($project)->getFirstNodeById($fileId) !== null) {
					return $project;
				}
			} catch (DoesNotExistException) {
				// obra apagada: tira da lista para não repetir a busca (e o erro) em toda leitura de arquivo
				$this->dropAudited((int)$id);
			} catch (Throwable $e) {
				$this->logger->error('bimcde: a obra com auditoria de leituras ' . $id . ' não pôde ser resolvida', ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		return null;
	}

	/** Registra a leitura de um arquivo da obra (`file.read`). */
	public function recordRead(Project $project, string $uid, File $file): void {
		$this->audit->log($project->getId(), $uid, 'file.read', 'file', (string)$file->getId(), ['name' => $file->getName()]);
	}

	private function dropAudited(int $projectId): void {
		$ids = array_map('intval', $this->appConfig->getValueArray(Application::APP_ID, self::AUDITED_KEY, []));
		$this->appConfig->setValueArray(Application::APP_ID, self::AUDITED_KEY, array_values(array_diff($ids, [$projectId])));
	}

	/** Mantém a lista curta de obras com auditoria de leituras (lida em toda leitura de arquivo). */
	private function syncAuditedList(Project $project): void {
		$ids = array_map('intval', $this->appConfig->getValueArray(Application::APP_ID, self::AUDITED_KEY, []));
		$ids = array_values(array_diff($ids, [$project->getId()]));
		if ($this->isAuditingReads($project)) {
			$ids[] = $project->getId();
		}
		sort($ids);
		$this->appConfig->setValueArray(Application::APP_ID, self::AUDITED_KEY, $ids);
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
