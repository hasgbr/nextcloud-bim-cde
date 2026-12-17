<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ProjectTemplate;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Operações de baixo nível da estrutura de uma obra (pastas, grupos gerenciados e shares
 * nativos), usadas pela criação (ProjectService, com compensação) e pelo reparo (RepairService,
 * sem compensação).
 *
 * Regras comuns: nunca sobrescreve nada existente (pasta ou grupo existentes → CONFLICT, salvo
 * nos métodos `ensure*`); a compensação de pasta só apaga pasta vazia.
 */
class StructureBuilder {
	public function __construct(
		private readonly ServiceAccount $serviceAccount,
		private readonly IGroupManager $groups,
		private readonly IShareManager $shares,
		private readonly ProjectShareMapper $projectShares,
		private readonly IRootFolder $rootFolder,
		private readonly IL10N $l,
	) {
	}

	/** Cria a pasta; com compensação, ela só é apagada se continuar vazia. */
	public function folder(Folder $parent, string $name, ?Compensation $comp = null): Folder {
		if ($parent->nodeExists($name)) {
			throw new ProjectException($this->l->t('The folder "%s" already exists.', [$parent->getName() . '/' . $name]), ProjectException::CONFLICT);
		}
		$folder = $parent->newFolder($name);
		$comp?->add('folder', static function () use ($folder): void {
			if ($folder->getDirectoryListing() === []) {
				$folder->delete();
			}
		});
		return $folder;
	}

	/** Pasta existente é reaproveitada (sem compensação); senão é criada. */
	public function ensureFolder(Folder $parent, string $name, ?Compensation $comp = null): Folder {
		if ($parent->nodeExists($name)) {
			$node = $parent->get($name);
			if (!$node instanceof Folder) {
				throw new ProjectException($this->l->t('"%s" exists in the service account and is not a folder.', [$name]), ProjectException::CONFLICT);
			}
			return $node;
		}
		return $this->folder($parent, $name, $comp);
	}

	/** Grupo gerenciado novo, com nome exibido e a conta de serviço como membro (ADR-003). */
	public function group(string $gid, string $displayName, ?Compensation $comp = null): IGroup {
		if ($this->groups->groupExists($gid)) {
			throw new ProjectException($this->l->t('The group "%s" already exists. Run the repair command.', [$gid]), ProjectException::CONFLICT);
		}
		$group = $this->groups->createGroup($gid);
		if ($group === null) {
			throw new \RuntimeException('createGroup falhou: ' . $gid);
		}
		$comp?->add('group', static function () use ($group): void {
			$group->delete();
		});
		$group->setDisplayName($displayName);
		$service = $this->serviceAccount->user();
		GroupSyncService::asApp(static fn () => $group->addUser($service));
		return $group;
	}

	/** Alvo da montagem de um share da obra na home dos membros. */
	public function target(Project $project, string $mountLabel): string {
		return ProjectService::MOUNT_PARENT . '/' . $project->getCode() . ' – ' . $mountLabel;
	}

	/** Rótulo da montagem de um tipo de share. */
	public function mountLabel(ProjectTemplate $template, string $kind, ?Team $team): string {
		return match ($kind) {
			ProjectShare::KIND_ROOT => $template->mounts['root'],
			ProjectShare::KIND_PUBLISHED => $template->mounts['published'],
			ProjectShare::KIND_MGMT => $template->mounts['mgmt'],
			ProjectShare::KIND_REF => $template->mounts['reference'],
			ProjectShare::KIND_SHARED => $template->areas['shared'],
			ProjectShare::KIND_ARCHIVED => $template->areas['archived'],
			ProjectShare::KIND_WIP => $template->wipMountLabel($team?->getCode() ?? '?'),
			default => throw new \InvalidArgumentException('tipo de share desconhecido: ' . $kind),
		};
	}

	/**
	 * Caminho, relativo à pasta da obra, da origem de um tipo de share.
	 */
	public function relativePathFor(ProjectTemplate $template, string $kind, ?Team $team): string {
		return match ($kind) {
			ProjectShare::KIND_ROOT => $template->root,
			ProjectShare::KIND_PUBLISHED => $template->root . '/' . $template->areas['published'],
			ProjectShare::KIND_MGMT => $template->root . '/' . $template->areas['mgmt'],
			ProjectShare::KIND_REF => $template->root . '/' . $template->areas['reference'],
			ProjectShare::KIND_SHARED => $template->root . '/' . $template->areas['shared'],
			ProjectShare::KIND_ARCHIVED => $template->root . '/' . $template->areas['archived'],
			ProjectShare::KIND_WIP => $template->wip . '/' . ($team?->getCode() ?? '?'),
			default => throw new \InvalidArgumentException('tipo de share desconhecido: ' . $kind),
		};
	}

	/**
	 * Pasta da obra na home do dono: `CDE/<CÓDIGO>` na conta de serviço (obra ISO) ou a pasta
	 * registrada pela importação (obra legada, ADR-004).
	 *
	 * @throws ProjectException se não existir
	 */
	public function projectRoot(Project $project): Folder {
		$owner = $project->getOwnerUid();
		$home = $owner === $this->serviceAccount->uid() ? $this->serviceAccount->folder() : $this->rootFolder->getUserFolder($owner);
		$path = $project->getRootPath() ?? (ProjectService::BASE_FOLDER . '/' . $project->getCode());
		$node = $home->nodeExists($path) ? $home->get($path) : null;
		if (!$node instanceof Folder) {
			throw new ProjectException($this->l->t('The folder of project "%s" was not found.', [$project->getCode()]), ProjectException::FAILED);
		}
		return $node;
	}

	/**
	 * Share nativo de grupo (sem linha no banco), como a conta dona da obra.
	 */
	public function nativeShare(Project $project, Folder $node, string $gid, int $permissions, string $target, ?Compensation $comp = null): IShare {
		$owner = $project->getOwnerUid();
		$share = $this->shares->newShare();
		$share->setNode($node);
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setSharedWith($gid);
		$share->setPermissions($permissions);
		$share->setSharedBy($owner);
		$share->setShareOwner($owner);
		$share->setTarget($target);
		// os avisos são do app (fase 4), não um e-mail por share
		$share->setMailSend(false);
		$share = $this->shares->createShare($share);
		$comp?->add('share', function () use ($share): void {
			$this->shares->deleteShare($share);
		});
		return $share;
	}

	/**
	 * Share nativo de grupo + linha em `bimcde_shares`.
	 */
	public function share(Project $project, string $kind, ?int $teamId, Folder $node, IGroup $group, int $permissions, string $mountLabel, ?Compensation $comp = null): ProjectShare {
		$share = $this->nativeShare($project, $node, $group->getGID(), $permissions, $this->target($project, $mountLabel), $comp);
		$row = new ProjectShare();
		$row->setProjectId($project->getId());
		$row->setKind($kind);
		$row->setTeamId($teamId);
		$row->setNcShareId((int)$share->getId());
		$row->setGroupId($group->getGID());
		$row->setPermissions($permissions);
		$row = $this->projectShares->insert($row);
		$comp?->add('share row', function () use ($row): void {
			$this->projectShares->delete($row);
		});
		return $row;
	}
}
