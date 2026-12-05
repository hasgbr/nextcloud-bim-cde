<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\BackgroundJob\RestoreTrashItemJob;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Model\TrashEntry;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * "Lixeira da obra" (etapa 1.10): lista e restaura o que os membros excluíram do WIP.
 *
 * O que um membro exclui num share da conta de serviço vai para a lixeira da **conta de serviço**
 * (docs/research/nc35-trash-1.10.md §1). Esta classe mostra só a parte que cabe a cada pessoa:
 * - administrador da obra: todo o WIP da obra;
 * - líder de equipe: o WIP das equipes que lidera, só o que está **dentro** da pasta da equipe;
 * - os demais papéis: nada.
 *
 * Segurança (anti-IDOR): o cliente envia só `trashName` + `fileId`. O servidor resolve o item na
 * lixeira, deriva o escopo do papel do chamador e **revalida o caminho do item resolvido**; item
 * fora do escopo e item inexistente dão a mesma resposta. O job repete tudo na hora de restaurar,
 * porque o papel ou o item podem ter mudado.
 *
 * Só itens de raiz são restauráveis: um arquivo dentro de uma pasta excluída voltaria para a raiz
 * da conta de serviço, fora da obra (§4.2). Restaura-se a pasta inteira.
 */
class ProjectTrashService {
	public const MAX_LIMIT = 200;

	public function __construct(
		private readonly TrashGateway $gateway,
		private readonly ProjectAccessService $access,
		private readonly ProjectService $projects,
		private readonly ProjectMapper $projectMapper,
		private readonly TeamMapper $teams,
		private readonly StructureBuilder $builder,
		private readonly ServiceAccount $account,
		private readonly AuditService $audit,
		private readonly IJobList $jobs,
		private readonly IUserManager $users,
		private readonly INotificationManager $notifications,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{available: bool, total: int, items: list<array{trashName: string, fileId: int, name: string, path: string, team: ?string, isDir: bool, size: int, mime: string, deletedAt: int, deletedBy: ?array{uid: string, name: string}}>}
	 * @throws AccessDeniedException se o chamador não tem acesso à lixeira da obra
	 * @throws ProjectException se a obra não tem lixeira (legada)
	 */
	public function listFor(Project $project, string $uid, ?string $team, int $limit, int $offset): array {
		$prefixes = $this->prefixesOf($project, $uid);
		if (!$this->gateway->available()) {
			return ['available' => false, 'total' => 0, 'items' => []];
		}
		$base = $this->baseOf($project);
		$wip = $this->wipRootOf($project);
		$rows = [];
		foreach ($this->gateway->list() as $entry) {
			$loc = self::normalize($entry->location);
			if ($loc === null || !self::within($loc, $prefixes)) {
				continue;
			}
			$teamCode = explode('/', substr($loc, strlen($wip) + 1))[0];
			if ($team !== null && $team !== $teamCode) {
				continue;
			}
			$rows[] = [
				'trashName' => $entry->trashName,
				'fileId' => $entry->fileId,
				'name' => $entry->name,
				'path' => substr($loc, strlen($base) + 1),
				'team' => $teamCode === '' ? null : $teamCode,
				'isDir' => $entry->isDir,
				'size' => $entry->size,
				'mime' => $entry->mime,
				'deletedAt' => $entry->deletedAt,
				'deletedBy' => $entry->deletedBy === null ? null : [
					'uid' => $entry->deletedBy,
					'name' => $this->users->getDisplayName($entry->deletedBy) ?? $entry->deletedBy,
				],
			];
		}
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		return ['available' => true, 'total' => count($rows), 'items' => array_slice($rows, max(0, $offset), $limit)];
	}

	/**
	 * Autoriza e enfileira a restauração (feita pelo cron como conta de serviço).
	 *
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND se o item não existe ou está fora do escopo (mesma resposta)
	 */
	public function requestRestore(Project $project, string $uid, string $trashName, int $fileId): void {
		$prefixes = $this->prefixesOf($project, $uid);
		if ($project->getStatus() !== 'active') {
			throw new ProjectException($this->l->t('The project is closed: nothing can be restored.'), ProjectException::CONFLICT);
		}
		$entry = $this->gateway->find($trashName, $fileId);
		$loc = $entry === null ? null : self::normalize($entry->location);
		if ($entry === null || $loc === null || !self::within($loc, $prefixes)) {
			throw new ProjectException($this->l->t('The item was not found in the project trash.'), ProjectException::NOT_FOUND);
		}
		$this->audit->log($project->getId(), $uid, 'trash.restore_requested', 'file', (string)$fileId, [
			'name' => $entry->name,
			'location' => $loc,
			'deletedBy' => $entry->deletedBy,
		]);
		$this->jobs->add(RestoreTrashItemJob::class, [
			'projectId' => $project->getId(),
			'requestedBy' => $uid,
			'trashName' => $entry->trashName,
			'fileId' => $entry->fileId,
		]);
	}

	/**
	 * Restaura o item (chamado pelo job, em processo CLI). Nunca lança: o resultado vai para a
	 * auditoria e para uma notificação ao solicitante.
	 */
	public function performRestore(int $projectId, string $uid, string $trashName, int $fileId): bool {
		$name = $trashName;
		try {
			$project = $this->projectMapper->find($projectId);
			$prefixes = $this->prefixesOf($project, $uid);
			if ($project->getStatus() !== 'active') {
				throw new ProjectException($this->l->t('The project is closed: nothing can be restored.'), ProjectException::CONFLICT);
			}
			$entry = $this->gateway->find($trashName, $fileId);
			$loc = $entry === null ? null : self::normalize($entry->location);
			if ($entry === null || $loc === null || !self::within($loc, $prefixes)) {
				throw new ProjectException($this->l->t('The item is no longer in the project trash.'), ProjectException::NOT_FOUND);
			}
			$name = $entry->name;
			$destination = $this->prepareDestination($project, $loc);
			$this->gateway->restore($entry);
			$this->verify($project, $entry, $destination);
			$this->audit->log($projectId, $uid, 'trash.restore_done', 'file', (string)$fileId, ['name' => $name, 'location' => $loc]);
			$this->notify($uid, $projectId, 'trash_restored', $project->getCode(), $name);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao restaurar da lixeira da obra', ['app' => 'bimcde', 'exception' => $e]);
			$reason = $e instanceof ProjectException ? $e->getMessage() : 'error';
			try {
				$this->audit->log($projectId, $uid, 'trash.restore_failed', 'file', (string)$fileId, ['name' => $name, 'reason' => $reason]);
				$code = isset($project) ? $project->getCode() : '';
				$this->notify($uid, $projectId, 'trash_restore_failed', $code, $name);
			} catch (Throwable) {
			}
			return false;
		}
	}

	/**
	 * Garante a pasta pai de destino dentro do WIP (o core a manda para a raiz da conta se ela
	 * sumiu) e devolve o caminho dela, relativo à home da conta.
	 */
	private function prepareDestination(Project $project, string $loc): string {
		$this->builder->projectRoot($project); // a obra precisa existir; nunca recriar a raiz
		$parent = dirname($loc);
		$cursor = $this->account->folder();
		foreach (explode('/', $parent) as $segment) {
			$cursor = $this->builder->ensureFolder($cursor, $segment);
		}
		return $parent;
	}

	/**
	 * Confere que o item saiu da lixeira e está dentro da obra; se o core o deixou na raiz da
	 * conta, move para a pasta de origem.
	 *
	 * @throws ProjectException se não foi restaurado
	 */
	private function verify(Project $project, TrashEntry $entry, string $parentPath): void {
		if ($this->gateway->find($entry->trashName, $entry->fileId) !== null) {
			throw new ProjectException($this->l->t('The trash bin did not restore the item.'), ProjectException::FAILED);
		}
		$home = $this->account->folder();
		$root = $this->builder->projectRoot($project);
		if ($root->getFirstNodeById($entry->fileId) !== null) {
			return;
		}
		$node = $home->getFirstNodeById($entry->fileId);
		if ($node === null) {
			throw new ProjectException($this->l->t('The restored item was not found.'), ProjectException::FAILED);
		}
		$target = $home->get($parentPath);
		if (!$target instanceof Folder) {
			throw new ProjectException($this->l->t('The restored item was not found.'), ProjectException::FAILED);
		}
		$node->move($target->getFullPath($target->getNonExistingName($node->getName())));
	}

	/**
	 * Prefixos, relativos à home da conta de serviço, em que o usuário pode agir.
	 *
	 * @return list<string> cada item casa só os caminhos **abaixo** do prefixo
	 * @throws AccessDeniedException
	 * @throws ProjectException obra legada (sem WIP no formato ISO)
	 */
	private function prefixesOf(Project $project, string $uid): array {
		$pid = $project->getId();
		$roles = $this->access->getRoles($uid, $pid);
		$isAdmin = in_array(Role::Admin, $roles, true);
		$leadTeams = $isAdmin ? [] : $this->access->teamsOf($uid, $pid, Role::TeamLead);
		// o papel vem antes do modo: quem não participa não descobre quais obras são legadas
		if (!$isAdmin && $leadTeams === []) {
			throw new AccessDeniedException('No access to the project trash');
		}
		if ($project->getMode() !== 'iso') {
			throw new ProjectException($this->l->t('The project trash is available only in projects with the ISO structure.'), ProjectException::INVALID);
		}
		if ($isAdmin) {
			return [$this->wipRootOf($project)];
		}
		$prefixes = [];
		foreach ($leadTeams as $teamId) {
			try {
				$prefixes[] = $this->wipRootOf($project) . '/' . $this->teams->find($teamId)->getCode();
			} catch (DoesNotExistException) {
			}
		}
		if ($prefixes === []) {
			throw new AccessDeniedException('No access to the project trash');
		}
		return $prefixes;
	}

	private function baseOf(Project $project): string {
		return $project->getRootPath() ?? (ProjectService::BASE_FOLDER . '/' . $project->getCode());
	}

	private function wipRootOf(Project $project): string {
		return $this->baseOf($project) . '/' . $this->projects->templateOf($project)->wip;
	}

	/**
	 * Caminho sem barras repetidas ou iniciais, em NFC; null se tiver `.` ou `..`.
	 */
	public static function normalize(string $path): ?string {
		if (class_exists(\Normalizer::class)) {
			$path = \Normalizer::normalize($path, \Normalizer::FORM_C) ?: $path;
		}
		$out = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '') {
				continue;
			}
			if ($segment === '.' || $segment === '..') {
				return null;
			}
			$out[] = $segment;
		}
		return $out === [] ? null : implode('/', $out);
	}

	/**
	 * Se o caminho está **abaixo** de algum prefixo (segmento a segmento: `ELE` não casa `ELE2`).
	 *
	 * @param list<string> $prefixes
	 */
	public static function within(string $path, array $prefixes): bool {
		foreach ($prefixes as $prefix) {
			if (str_starts_with($path, $prefix . '/')) {
				return true;
			}
		}
		return false;
	}

	private function notify(string $uid, int $projectId, string $subject, string $code, string $name): void {
		$n = $this->notifications->createNotification();
		$n->setApp('bimcde')
			->setUser($uid)
			->setDateTime($this->time->getDateTime())
			->setObject('project', (string)$projectId)
			->setSubject($subject, ['project' => $code, 'name' => $name]);
		$this->notifications->notify($n);
	}
}
