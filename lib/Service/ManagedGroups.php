<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Model\Role;

/**
 * Nomes dos grupos gerenciados pelo app (`bimcde-<id da obra>-<sufixo>`).
 *
 * O id usa o número da obra, nunca o nome (R-10); o nome exibido traz só o código. A composição
 * dos grupos é **derivada** das participações (GroupSyncService): alterações feitas fora do app
 * são auditadas e desfeitas pelo repair.
 */
final class ManagedGroups {
	public const PREFIX = 'bimcde-';

	private function __construct() {
	}

	public static function members(int $projectId): string {
		return self::PREFIX . $projectId . '-membros';
	}

	public static function readers(int $projectId): string {
		return self::PREFIX . $projectId . '-leitores';
	}

	/**
	 * Grupo antigo de gestão (admin e lead), que dava escrita em Gestão e Referência até a 0.5.1.
	 * Hoje essa escrita vem dos grupos de papel (ADR-011); o repair remove os shares e o grupo.
	 */
	public static function management(int $projectId): string {
		return self::PREFIX . $projectId . '-gestao';
	}

	/**
	 * Grupo de um papel na obra (todos os participantes com esse papel). Recebe os shares que a
	 * aba "Permissões" configura por papel e área (ADR-011).
	 */
	public static function role(int $projectId, Role $role): string {
		return self::PREFIX . $projectId . '-papel-' . $role->value;
	}

	public static function team(int $projectId, string $teamCode): string {
		return self::PREFIX . $projectId . '-eq-' . $teamCode;
	}

	/** Id da obra de um grupo gerenciado, ou null se o grupo não é do app. */
	public static function projectIdOf(string $gid): ?int {
		return preg_match('/^' . preg_quote(self::PREFIX, '/') . '(\d+)-/', $gid, $m) === 1 ? (int)$m[1] : null;
	}

	/**
	 * Grupos (sem o de equipe) a que um papel dá direito. A equipe é tratada à parte, porque
	 * depende do código da equipe.
	 *
	 * - reader: o publicado (`leitores`);
	 * - demais: a árvore da obra (`membros`);
	 * - todos: o grupo do papel, que recebe os shares configurados na aba "Permissões".
	 *
	 * @return list<string>
	 */
	public static function forRole(int $projectId, Role $role): array {
		return [
			$role === Role::Reader ? self::readers($projectId) : self::members($projectId),
			self::role($projectId, $role),
		];
	}
}
