<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\AreaPermissions;
use OCA\BimCde\Model\Role;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Mantém a composição dos grupos gerenciados (`bimcde-<id>-*`) igual à derivada das
 * participações ativas da obra (camada 1: os shares nativos apontam para esses grupos).
 *
 * A conta de serviço é membro **de todos** os grupos gerenciados: o NC 35 só deixa um usuário
 * criar share para um grupo do qual participa quando `shareapi_only_share_with_group_members`
 * está ativo (core/Listener/RestrictInteractionListener.php). Ela não recebe montagem nenhuma,
 * porque o files_sharing ignora os shares de que o usuário é dono (MountProvider::filterShares).
 *
 * A composição desejada é recalculada do zero a cada sincronização (idempotente): um usuário com
 * dois papéis só sai de um grupo quando nenhum papel ativo o exige. Participações de grupos do
 * Nextcloud são expandidas para os usuários do grupo (o NC não tem grupos aninhados).
 *
 * Ao incluir alguém num grupo, as montagens dos shares desse grupo são recolocadas no alvo do
 * share (`/CDE/<CÓDIGO> – <área>`, R-07): no NC 35, o aceite automático de quem entra num grupo
 * cria o sub-share com o alvo padrão (`<share_folder>/<nome da pasta>`,
 * DefaultShareProvider::createUserSpecificGroupShare), ignorando o alvo do share de grupo.
 *
 * As composições são lidas do backend (`searchUsers('')`), não de `getUsers()`: o objeto IGroup
 * guarda a lista em cache e só a atualiza **depois** de disparar UserAdded/UserRemovedEvent.
 */
class GroupSyncService {
	/** Verdadeiro enquanto o próprio app altera grupos (o listener não audita como externo). */
	private static int $syncing = 0;

	public function __construct(
		private readonly MemberMapper $members,
		private readonly TeamMapper $teams,
		private readonly ProjectMapper $projects,
		private readonly IGroupManager $groups,
		private readonly IUserManager $users,
		private readonly ServiceAccount $serviceAccount,
		private readonly ProjectShareMapper $projectShares,
		private readonly IShareManager $shares,
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
	) {
	}

	public static function isSyncing(): bool {
		return self::$syncing > 0;
	}

	/**
	 * Executa uma alteração de grupo gerenciado feita pelo próprio app (não é auditada como
	 * alteração externa pelo GroupMembershipListener).
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public static function asApp(callable $fn): mixed {
		self::$syncing++;
		try {
			return $fn();
		} finally {
			self::$syncing--;
		}
	}

	/**
	 * Composição desejada de cada grupo gerenciado da obra.
	 *
	 * @return array<string, array<string, true>> gid → (uid → true)
	 */
	public function desired(int $projectId): array {
		// obras legadas não têm grupos gerenciados (o acesso vem do share existente + máscara, 1.6)
		$project = $this->projects->find($projectId);
		if ($project->getMode() !== Project::MODE_ISO) {
			return [];
		}
		$teamGroup = [];
		$desired = [
			ManagedGroups::members($projectId) => [],
			ManagedGroups::readers($projectId) => [],
		];
		// grupos de papel: só os que recebem algum share pela aba "Permissões" (ADR-011)
		foreach (AreaPermissions::rolesWithGrants($project->getSettings()) as $role) {
			$desired[ManagedGroups::role($projectId, $role)] = [];
		}
		foreach ($this->teams->findByProject($projectId) as $team) {
			$gid = $team->getGroupId() ?? ManagedGroups::team($projectId, $team->getCode());
			$teamGroup[$team->getId()] = $gid;
			$desired[$gid] = [];
		}
		$service = $this->serviceAccount->uid();
		foreach (array_keys($desired) as $gid) {
			$desired[$gid][$service] = true;
		}
		foreach ($this->members->findActiveByProject($projectId) as $m) {
			$role = Role::tryFrom($m->getRole());
			if ($role === null) {
				continue;
			}
			$gids = array_values(array_filter(ManagedGroups::forRole($projectId, $role), static fn (string $g): bool => isset($desired[$g])));
			if ($role->requiresTeam() && isset($teamGroup[$m->getTeamId() ?? -1])) {
				$gids[] = $teamGroup[$m->getTeamId()];
			}
			foreach ($this->expand($m) as $uid) {
				foreach ($gids as $gid) {
					$desired[$gid][$uid] = true;
				}
			}
		}
		return $desired;
	}

	/**
	 * Aplica a composição desejada aos grupos do Nextcloud (ou só calcula, com `$apply = false`).
	 *
	 * @return array{added: list<string>, removed: list<string>, missing: list<string>} pares
	 *                                                                                  "gid:uid" alterados e grupos ausentes (o repair recria)
	 */
	public function sync(int $projectId, bool $apply = true): array {
		$added = $removed = $missing = [];
		$sharesByGroup = [];
		foreach ($this->projectShares->findByProject($projectId) as $row) {
			$gid = $row->getGroupId();
			$shareId = $row->getNcShareId();
			if ($gid !== null && $shareId !== null) {
				$sharesByGroup[$gid][] = $shareId;
			}
		}
		$service = $this->serviceAccount->uid();
		self::$syncing++;
		try {
			foreach ($this->desired($projectId) as $gid => $want) {
				$group = $this->groups->get($gid);
				if ($group === null) {
					$missing[] = $gid;
					$this->logger->warning('bimcde: grupo gerenciado ausente: ' . $gid, ['app' => 'bimcde']);
					continue;
				}
				$have = [];
				foreach ($group->searchUsers('') as $user) {
					$have[$user->getUID()] = $user;
				}
				foreach (array_diff_key($want, $have) as $uid => $_) {
					$user = $this->users->get((string)$uid);
					if ($user !== null) {
						$added[] = $gid . ':' . $uid;
						if ($apply) {
							$group->addUser($user);
							if ($uid !== $service) {
								$this->placeMounts($user, $sharesByGroup[$gid] ?? []);
							}
						}
					}
				}
				foreach (array_diff_key($have, $want) as $uid => $user) {
					$removed[] = $gid . ':' . $uid;
					if ($apply) {
						$group->removeUser($user);
					}
				}
			}
		} finally {
			self::$syncing--;
		}
		return ['added' => $added, 'removed' => $removed, 'missing' => $missing];
	}

	/**
	 * Montagens de membros fora do alvo do share (ex.: o membro moveu ou renomeou a pasta).
	 * Por padrão só lista (o plano manda não forçar); com `$fix`, recoloca no alvo.
	 *
	 * @return list<string> "uid: alvo atual → alvo esperado"
	 */
	public function misplacedMounts(int $projectId, bool $fix = false): array {
		$service = $this->serviceAccount->uid();
		$out = [];
		$desired = $this->desired($projectId);
		foreach ($this->projectShares->findByProject($projectId) as $row) {
			$gid = $row->getGroupId();
			$shareId = $row->getNcShareId();
			if ($gid === null || $shareId === null) {
				continue;
			}
			try {
				$share = $this->shares->getShareById('ocinternal:' . $shareId);
			} catch (Throwable) {
				continue; // share ausente: o repair trata
			}
			$expected = $share->getTarget();
			foreach (array_keys($desired[$gid] ?? []) as $uid) {
				$uid = (string)$uid;
				if ($uid === $service) {
					continue;
				}
				$current = null;
				foreach ($this->shares->getSharedWith($uid, IShare::TYPE_GROUP, $share->getNode(), -1) as $userShare) {
					if ($userShare->getId() === $share->getId()) {
						$current = $userShare->getTarget();
					}
				}
				if ($current !== null && $current !== $expected) {
					$out[] = $uid . ': ' . $current . ' → ' . $expected;
					$user = $this->users->get($uid);
					if ($fix && $user !== null) {
						$this->placeMounts($user, [$shareId]);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Coloca no lugar padrão a montagem de um share recém-criado para quem já está no grupo
	 * (o NC aceita o share na hora, com o alvo `/<nome da pasta>`; ADR-003, achado 2).
	 */
	public function placeShareForGroup(int $ncShareId, string $gid): void {
		$group = $this->groups->get($gid);
		if ($group === null) {
			return;
		}
		$service = $this->serviceAccount->uid();
		foreach ($group->searchUsers('') as $user) {
			if ($user->getUID() !== $service) {
				$this->placeMounts($user, [$ncShareId]);
			}
		}
	}

	/**
	 * Recoloca as montagens do usuário nos alvos dos shares (`/CDE/…`), criando a pasta `/CDE` da
	 * home dele se faltar. Falhas só são registradas: o acesso já foi dado; a montagem fica no
	 * lugar padrão e o repair avisa.
	 *
	 * @param list<int> $ncShareIds
	 */
	private function placeMounts(IUser $user, array $ncShareIds): void {
		if ($ncShareIds === []) {
			return;
		}
		try {
			$home = $this->rootFolder->getUserFolder($user->getUID());
			$parent = ltrim(ProjectService::MOUNT_PARENT, '/');
			if (!$home->nodeExists($parent)) {
				$home->newFolder($parent);
			} elseif (!$home->get($parent) instanceof Folder) {
				$this->logger->warning('bimcde: "' . $parent . '" não é pasta na home de um membro; montagens no lugar padrão', ['app' => 'bimcde']);
				return;
			}
			foreach ($ncShareIds as $id) {
				$share = $this->shares->getShareById('ocinternal:' . $id);
				$this->shares->moveShare($share, $user->getUID());
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: não foi possível posicionar as montagens de um membro', ['app' => 'bimcde', 'exception' => $e]);
		}
	}

	/** @return list<string> uids de um principal (usuário existente ou usuários do grupo) */
	private function expand(Member $m): array {
		if ($m->getPrincipalType() === Member::PRINCIPAL_USER) {
			return $this->users->userExists($m->getPrincipalId()) ? [$m->getPrincipalId()] : [];
		}
		$group = $this->groups->get($m->getPrincipalId());
		return $group === null ? [] : array_values(array_map(static fn (IUser $u) => $u->getUID(), $group->searchUsers('')));
	}
}
