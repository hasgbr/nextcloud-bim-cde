<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Naming\NamingValidator;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Metadados e histórico de um contêiner para a interface (etapa 5.4): estado, revisão, adequação,
 * classificação e a linha do tempo imutável de decisões (quem, quando, o quê, comentário, checksum).
 *
 * Tudo sai no idioma de quem lê (códigos de revisão, rótulos de adequação) e só para quem pode ver o
 * contêiner (`ReviewService::canSeeContainer`). Os links para abrir cada revisão só aparecem se o
 * usuário enxerga o arquivo.
 */
class ContainerHistoryService {
	public function __construct(
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly FileContextService $context,
		private readonly ReviewService $reviews,
		private readonly PackageService $packages,
		private readonly SuitabilityService $suitability,
		private readonly StateFormatter $formatter,
		private readonly IUserManager $users,
		private readonly IL10N $l,
		private readonly IntegrityStore $integrity,
		private readonly ProjectAccessService $access,
	) {
	}

	/**
	 * O contêiner de um arquivo (o ID é o nome sem a extensão), com o histórico.
	 *
	 * @return ?array<string, mixed> null se o usuário não enxerga o arquivo; `['container' => null]` se o
	 *                               arquivo não pertence a nenhum contêiner (ainda não foi enviado para revisão)
	 */
	public function forFile(string $uid, int $fileId, string $lang): ?array {
		$ctx = $this->context->resolve($uid, $fileId);
		if ($ctx === null) {
			return null;
		}
		if (!$ctx['inProject'] || $ctx['project'] === null || $ctx['isDir']) {
			return ['container' => null];
		}
		try {
			$project = $this->projects->find($ctx['project']['id']);
			$container = $this->containers->findByContainerId($project->getId(), NamingValidator::withoutExtension($ctx['name']));
		} catch (DoesNotExistException) {
			return ['container' => null];
		}
		if (!$this->reviews->canSeeContainer($project, $uid, $container)) {
			return ['container' => null];
		}
		return $this->detail($project, $uid, $container, $lang);
	}

	/**
	 * Um contêiner da obra pelo id, ou null se não existe ou o usuário não pode vê-lo.
	 *
	 * @return ?array<string, mixed>
	 */
	public function forContainerId(Project $project, string $uid, int $containerId, string $lang): ?array {
		try {
			$c = $this->containers->find($containerId);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($c->getProjectId() !== $project->getId() || !$this->reviews->canSeeContainer($project, $uid, $c)) {
			return null;
		}
		return $this->detail($project, $uid, $c, $lang);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function detail(Project $project, string $uid, Container $c, string $lang): array {
		$suitability = [];
		foreach ($this->suitability->forProject($project->getId(), $lang) as $s) {
			$suitability[$s['code']] = $s['label'];
		}
		$team = $this->teams->find($c->getTeamId());
		$history = [];
		foreach ($this->revisions->findByContainer($c->getId()) as $r) {
			$history[] = $this->row($project, $uid, $c, $r);
		}
		return [
			'container' => $this->reviews->presentContainer($c) + [
				'suitabilityLabel' => $c->getSuitabilityCode() === null ? null : ($suitability[$c->getSuitabilityCode()] ?? $c->getSuitabilityCode()),
				'teamCode' => $team->getCode(),
				'teamName' => $team->getName(),
				'wipFileId' => $this->openable($uid, $c->getFileidWip()),
				'sharedFileId' => $this->openable($uid, $c->getFileidShared()),
				// só quem administra a obra vê o aviso (o resultado da verificação é dele)
				'integrityWarning' => $this->integrity->hasWarning($project->getId(), $c->getId()) && in_array(Role::Admin, $this->access->getRoles($uid, $project->getId()), true),
			],
			'history' => $history,
		];
	}

	/** @return array<string, mixed> */
	private function row(Project $project, string $uid, Container $c, ContainerRevision $r): array {
		$state = ContainerState::tryFrom($r->getState()) ?? ContainerState::Wip;
		// o histórico guarda só números: o código é montado aqui, no idioma de quem lê
		$code = $this->formatter->code(match ($state) {
			ContainerState::Published => new RevisionState(ContainerState::Published, 0, $r->getRevNumber()),
			ContainerState::Archived => new RevisionState(ContainerState::Archived, 0, 0, 0, $r->getRevNumber()),
			default => new RevisionState(ContainerState::Shared, $r->getRevNumber()),
		}, $this->l);
		$fileId = null;
		if ($r->getDecision() === 'approved' && $state === ContainerState::Shared) {
			$fileId = $r->getRevNumber() === $c->getSharedRev()
				? $this->openable($uid, $c->getFileidShared())
				: $this->openable($uid, $this->reviews->archivedFile($project, $c, $r->getRevNumber())?->getId());
		}
		if ($r->getDecision() === 'accepted' && $state === ContainerState::Published) {
			// a publicação vigente ou, depois de substituída, a cópia arquivada dela
			$fileId = $r->getRevNumber() === $c->getPublishedRev()
				? $this->openable($uid, $c->getFileidPublished())
				: $this->openable($uid, $this->packages->archivedPublishedFile($project, $c, $r->getRevNumber())?->getId());
		}
		$checklist = $r->getChecklistResult();
		$changes = is_array($checklist) && is_array($checklist['changes'] ?? null) ? array_values(array_filter($checklist['changes'], 'is_string')) : [];
		$user = $this->users->get($r->getActorUid());
		return [
			'id' => $r->getId(),
			'decision' => $r->getDecision(),
			'state' => $r->getState(),
			'code' => $code,
			'revNumber' => $r->getRevNumber(),
			'versionNumber' => $r->getVersionNumber(),
			'actor' => $r->getActorUid(),
			// usuário excluído: o registro guarda só o uid; a tela mostra "usuário removido"
			'actorName' => $user?->getDisplayName(),
			'at' => $r->getDecidedAt(),
			'comment' => $r->getComment(),
			'changes' => $changes,
			'sha256' => $r->getSha256(),
			'size' => $r->getSize(),
			'fileId' => $fileId,
		];
	}

	/** O id do arquivo, se o usuário o enxerga (é o que permite abrir o link). */
	private function openable(string $uid, ?int $fileId): ?int {
		if ($fileId === null) {
			return null;
		}
		$ctx = $this->context->resolve($uid, $fileId);
		return $ctx !== null && !$ctx['isDir'] ? $fileId : null;
	}
}
