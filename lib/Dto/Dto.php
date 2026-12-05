<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Dto;

use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\Team;
use OCA\BimCde\ResponseDefinitions;
use OCA\BimCde\Storage\ProjectMountResolver;

/**
 * Converte entidades para o formato das respostas da API (camelCase, só os campos que a interface
 * usa). Campos internos (ids de arquivo, caminho na conta de serviço, template, grupos
 * gerenciados) nunca saem por aqui.
 *
 * @psalm-import-type BimCdeProject from ResponseDefinitions
 * @psalm-import-type BimCdeTeam from ResponseDefinitions
 * @psalm-import-type BimCdeMember from ResponseDefinitions
 * @psalm-import-type BimCdeAuditEntry from ResponseDefinitions
 * @psalm-import-type BimCdeAccess from ResponseDefinitions
 */
final class Dto {
	private function __construct() {
	}

	/** @return BimCdeTeam */
	public static function team(Team $t): array {
		return [
			'id' => $t->getId(),
			'code' => $t->getCode(),
			'name' => $t->getName(),
			'organization' => $t->getOrganization(),
		];
	}

	/**
	 * @param list<string> $roles papéis do usuário que pediu
	 * @param list<Team> $teams
	 * @return BimCdeProject
	 */
	public static function project(Project $p, array $roles, array $teams): array {
		return [
			'id' => $p->getId(),
			'code' => $p->getCode(),
			'name' => $p->getName(),
			'description' => $p->getDescription(),
			'status' => $p->getStatus(),
			'mode' => $p->getMode(),
			'createdAt' => $p->getCreatedAt(),
			'createdBy' => $p->getCreatedBy(),
			'mask' => ProjectMountResolver::isMasked($p),
			'roles' => $roles,
			'teams' => array_map(self::team(...), $teams),
		];
	}

	/** @return BimCdeMember */
	public static function member(Member $m, string $displayName): array {
		return [
			'id' => $m->getId(),
			'principalType' => $m->getPrincipalType(),
			'principalId' => $m->getPrincipalId(),
			'displayName' => $displayName,
			'role' => $m->getRole(),
			'teamId' => $m->getTeamId(),
			'addedAt' => $m->getAddedAt(),
			'addedBy' => $m->getAddedBy(),
			'endedAt' => $m->getEndedAt(),
			'endedBy' => $m->getEndedBy(),
			'endReason' => $m->getEndReason(),
		];
	}

	/** @return BimCdeAuditEntry */
	public static function audit(AuditEntry $e): array {
		/** @var array<string, mixed> $data */
		$data = $e->getData() ?? [];
		return [
			'id' => $e->getId(),
			'actor' => $e->getActorUid(),
			'action' => $e->getAction(),
			'objectType' => $e->getObjectType(),
			'objectId' => $e->getObjectId(),
			'data' => $data,
			'createdAt' => $e->getCreatedAt(),
		];
	}

	/**
	 * @param array{path: string, exists: bool, is_dir: bool, memberships: list<string>, groups: list<string>, shares: list<array{kind: string, team: ?string, group: string, source: string, permissions: int, member: bool}>, effective: ?int, user_path: ?string, layer2: int, layer2_active: bool, structural: bool} $r
	 * @return BimCdeAccess
	 */
	public static function access(array $r): array {
		return [
			'path' => $r['path'],
			'exists' => $r['exists'],
			'isDir' => $r['is_dir'],
			'memberships' => $r['memberships'],
			'groups' => $r['groups'],
			'shares' => $r['shares'],
			'effective' => $r['effective'],
			'userPath' => $r['user_path'],
			'layer2' => $r['layer2'],
			'layer2Active' => $r['layer2_active'],
			'structural' => $r['structural'],
		];
	}
}
