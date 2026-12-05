<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Storage;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\PathRuleResolver;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ProjectService;
use OCP\Files\IRootFolder;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Decide se uma montagem de share precisa da máscara e monta a MaskPolicy dela (etapa 1.6).
 *
 * Só usa API pública. Etapas:
 * 1. na montagem do sistema de arquivos do usuário (barato, sem carregar nós): o dono do share
 *    tem alguma obra legada **ativa** com a máscara **ligada**? Se não, a montagem fica como está;
 * 2. na primeira consulta de permissão (preguiçoso): localiza, na home do dono, a pasta de origem
 *    do share e a pasta de cada obra (pelo **fileid** gravado, para continuar valendo se a pasta
 *    for renomeada), calcula a relação entre elas e lê as regras e as participações do usuário.
 *
 * Nada fica em cache entre requisições: obras, regras e participações são lidas do banco a cada
 * requisição, então uma regra nova ou uma participação encerrada valem na requisição seguinte, em
 * todos os servidores, sem invalidação de cache (ver o adendo da 1.6 no ADR-001).
 */
class ProjectMountResolver {
	/** @var ?array<string, list<Project>> dono → obras mascaradas (memo por processo/requisição) */
	private ?array $byOwner = null;

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly AclRuleMapper $aclRules,
		private readonly ProjectService $projectService,
		private readonly ProjectAccessService $access,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Política para o usuário `$uid` numa montagem do share `$share`, ou null se nenhuma obra
	 * mascarada pertence ao dono do share (a montagem não é embrulhada).
	 */
	public function policyFor(string $uid, IShare $share): ?MaskPolicy {
		$owner = $share->getShareOwner();
		if ($owner === $uid) {
			return null;
		}
		$projects = $this->maskedProjectsOf($owner);
		if ($projects === []) {
			return null;
		}
		$nodeId = $share->getNodeId();
		return new MaskPolicy(
			fn (): array => $this->bindings($uid, $owner, $nodeId, $projects),
			function (Throwable $e) use ($uid, $nodeId): void {
				$this->logger->error('bimcde: máscara não calculada; montagem tratada como somente leitura', [
					'app' => Application::APP_ID, 'user' => $uid, 'fileid' => $nodeId, 'exception' => $e,
				]);
			},
		);
	}

	/** Esquece o memo (testes e processos longos). */
	public function reset(): void {
		$this->byOwner = null;
	}

	/**
	 * Se a obra está com a máscara ligada (obra legada com `settings.mask = true`). Uma obra
	 * encerrada continua mascarada, e só leitura para todos (ver bindings()).
	 */
	public static function isMasked(Project $project): bool {
		$settings = $project->getSettings();
		return $project->getMode() === Project::MODE_LEGACY
			&& is_array($settings)
			&& ($settings['mask'] ?? false) === true;
	}

	/** @return list<Project> */
	private function maskedProjectsOf(string $owner): array {
		if ($this->byOwner === null) {
			$this->byOwner = [];
			foreach ($this->projects->findByMode(Project::MODE_LEGACY) as $p) {
				if (self::isMasked($p)) {
					$this->byOwner[$p->getOwnerUid()][] = $p;
				}
			}
		}
		return $this->byOwner[$owner] ?? [];
	}

	/**
	 * @param list<Project> $projects
	 * @return list<array{relation: string, offset: string, resolver: PathRuleResolver, subjects: list<string>}>
	 */
	private function bindings(string $uid, string $owner, int $shareNodeId, array $projects): array {
		$home = $this->rootFolder->getUserFolder($owner);
		$source = $home->getFirstNodeById($shareNodeId);
		if ($source === null) {
			// a origem não está na home do dono (não deveria ocorrer): fail-closed pela MaskPolicy
			throw new \RuntimeException('Share source not found in the owner home');
		}
		$shareRel = (string)$home->getRelativePath($source->getPath());
		$out = [];
		foreach ($projects as $p) {
			$root = $home->getFirstNodeById((int)$p->getRootFileid());
			if ($root === null) {
				// pasta da obra apagada ou fora da home: nada a proteger nela
				continue;
			}
			$relation = MaskPolicy::relate($shareRel, (string)$home->getRelativePath($root->getPath()));
			if ($relation === null) {
				continue;
			}
			// obra encerrada: sem regras, tudo só leitura
			$active = $p->getStatus() === Project::STATUS_ACTIVE;
			$out[] = $relation + [
				'resolver' => new PathRuleResolver(
					$active ? PathRuleResolver::fromAclRules($this->aclRules->findByProject($p->getId())) : [],
					$this->projectService->structuralPaths($p),
				),
				'subjects' => $active ? PathRuleResolver::subjectsFor($this->access->memberships($uid, $p->getId())) : [],
			];
		}
		return $out;
	}
}
