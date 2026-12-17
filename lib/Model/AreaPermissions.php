<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Permissões por papel e área de uma obra ISO, editáveis pelo administrador da obra (ADR-011).
 *
 * Cada célula papel × área tem um nível: `none`, `read` ou `write` (ler, alterar, criar, excluir).
 * Sem nada gravado, vale o modelo do plano (fase 1), que é o comportamento das versões anteriores.
 * O que o administrador muda fica em `bimcde_projects.settings['area_permissions']` (papel → área →
 * nível, só as células alteradas valem; o resto segue o padrão).
 *
 * Limites fixos, porque a camada 1 só **soma** permissões (shares nativos de grupo):
 * - quem não é leitor sempre **lê** as áreas da árvore `Obra/` (o share único de `Obra/` dá essa
 *   leitura; tirá-la exigiria quebrar a montagem `<Obra> – CDE` em várias);
 * - o leitor sempre lê o Publicado (é a montagem dele);
 * - o administrador sempre escreve em Gestão e Referência (para não se trancar fora);
 * - quem é de equipe sempre escreve no WIP da própria equipe (`wip_own`, não editável).
 *
 * As áreas "sensíveis" (Compartilhado, Publicado, Arquivado e o WIP das outras equipes) só mudam com
 * confirmação expressa: escrita nelas permite alterar arquivos fora do fluxo de revisão (ISO-06) e
 * leitura do WIP alheio contraria o ISO-05. A auditoria registra a confirmação.
 */
final class AreaPermissions {
	public const SETTINGS_KEY = 'area_permissions';

	public const NONE = 'none';
	public const READ = 'read';
	public const WRITE = 'write';
	public const LEVELS = [self::NONE, self::READ, self::WRITE];

	/** Colunas editáveis, com as chaves da matriz (PermissionMatrixService::COLUMNS). */
	public const AREAS = ['mgmt', 'shared', 'published', 'archived', 'reference', 'wip_other'];
	/** Áreas da árvore `Obra/` (as demais são WIP). */
	public const TREE_AREAS = ['mgmt', 'shared', 'published', 'archived', 'reference'];
	/** Áreas que exigem confirmação expressa para mudar. */
	public const SENSITIVE = ['shared', 'published', 'archived', 'wip_other'];

	private function __construct() {
	}

	/** Bits de share de um nível (0 para `none`). */
	public static function bits(string $level): int {
		return match ($level) {
			self::WRITE => Permission::READ | Permission::UPDATE | Permission::CREATE | Permission::DELETE,
			self::READ => Permission::READ,
			default => 0,
		};
	}

	/** Nível mínimo de uma célula. */
	public static function floor(Role $role, string $area): string {
		if ($role === Role::Admin && ($area === 'mgmt' || $area === 'reference')) {
			return self::WRITE;
		}
		return self::base($role, $area);
	}

	/**
	 * O que os shares fixos (`Obra/` para os membros, Publicado para os leitores) já dão, sem share
	 * de papel.
	 */
	public static function base(Role $role, string $area): string {
		if ($role === Role::Reader) {
			return $area === 'published' ? self::READ : self::NONE;
		}
		return in_array($area, self::TREE_AREAS, true) ? self::READ : self::NONE;
	}

	/** Nível do modelo do plano (sem nada gravado). */
	public static function default(Role $role, string $area): string {
		if (($role === Role::Admin || $role === Role::Lead) && ($area === 'mgmt' || $area === 'reference')) {
			return self::WRITE;
		}
		return self::floor($role, $area);
	}

	/**
	 * Níveis que a célula aceita, do mínimo à escrita. Uma opção só = célula travada.
	 *
	 * @return list<string>
	 */
	public static function options(Role $role, string $area): array {
		if (!in_array($area, self::AREAS, true)) {
			return [];
		}
		$floor = array_search(self::floor($role, $area), self::LEVELS, true);
		return array_values(array_slice(self::LEVELS, (int)$floor));
	}

	public static function isSensitive(string $area): bool {
		return in_array($area, self::SENSITIVE, true);
	}

	/**
	 * Nível efetivo de uma célula: o gravado, se for válido para ela; senão o padrão.
	 *
	 * @param array<string, mixed>|null $settings `Project::getSettings()`
	 */
	public static function level(?array $settings, Role $role, string $area): string {
		$stored = $settings[self::SETTINGS_KEY][$role->value][$area] ?? null;
		if (is_string($stored) && in_array($stored, self::options($role, $area), true)) {
			return $stored;
		}
		return self::default($role, $area);
	}

	/**
	 * Todos os níveis efetivos.
	 *
	 * @param array<string, mixed>|null $settings
	 * @return array<string, array<string, string>> papel → área → nível
	 */
	public static function all(?array $settings): array {
		$out = [];
		foreach (Role::cases() as $role) {
			foreach (self::AREAS as $area) {
				$out[$role->value][$area] = self::level($settings, $role, $area);
			}
		}
		return $out;
	}

	/**
	 * Configurações com uma célula alterada. Quando o nível volta ao padrão, a entrada é removida.
	 *
	 * @param array<string, mixed>|null $settings
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException área desconhecida ou nível que a célula não aceita
	 */
	public static function with(?array $settings, Role $role, string $area, string $level): array {
		if (!in_array($level, self::options($role, $area), true)) {
			throw new \InvalidArgumentException('nível não permitido: ' . $role->value . '/' . $area . '/' . $level);
		}
		$settings ??= [];
		$stored = is_array($settings[self::SETTINGS_KEY] ?? null) ? $settings[self::SETTINGS_KEY] : [];
		$byRole = is_array($stored[$role->value] ?? null) ? $stored[$role->value] : [];
		if ($level === self::default($role, $area)) {
			unset($byRole[$area]);
		} else {
			$byRole[$area] = $level;
		}
		if ($byRole === []) {
			unset($stored[$role->value]);
		} else {
			$stored[$role->value] = $byRole;
		}
		if ($stored === []) {
			unset($settings[self::SETTINGS_KEY]);
		} else {
			$settings[self::SETTINGS_KEY] = $stored;
		}
		return $settings;
	}

	/**
	 * Shares de papel que a configuração exige: células acima do que os shares fixos dão.
	 *
	 * @param array<string, mixed>|null $settings
	 * @return list<array{role: Role, area: string, bits: int}>
	 */
	public static function grants(?array $settings): array {
		$out = [];
		foreach (Role::cases() as $role) {
			foreach (self::AREAS as $area) {
				$level = self::level($settings, $role, $area);
				if ($level !== self::base($role, $area)) {
					$out[] = ['role' => $role, 'area' => $area, 'bits' => self::bits($level)];
				}
			}
		}
		return $out;
	}

	/**
	 * Papéis que precisam de grupo próprio (têm ao menos um share de papel).
	 *
	 * @param array<string, mixed>|null $settings
	 * @return list<Role>
	 */
	public static function rolesWithGrants(?array $settings): array {
		$roles = [];
		foreach (self::grants($settings) as $g) {
			$roles[$g['role']->value] = $g['role'];
		}
		return array_values($roles);
	}
}
