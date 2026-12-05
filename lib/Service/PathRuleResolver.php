<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AclRule;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Model\PathRule;
use OCA\BimCde\Model\Permission;

/**
 * Calcula as permissões efetivas da camada 2 (máscara de storage, ADR-001) para um caminho.
 *
 * Classe pura: não depende do Nextcloud, para ser testada à exaustão e usada pela máscara (1.6),
 * pelo simulador de acesso (1.5/1.7) e por `occ bimcde:access:check`.
 *
 * Algoritmo:
 * 1. normaliza o caminho (barras invertidas, barras duplicadas, `.`; rejeita `..` e byte nulo);
 * 2. para cada sujeito do usuário (papel, equipe, papel@equipe), escolhe a regra de **prefixo
 *    mais longo** que casa com o caminho (`path === regra` ou `path` começa com `regra/`;
 *    a regra `''` é a raiz). Duas regras do mesmo sujeito no mesmo caminho somam bits;
 * 3. o resultado é o OR dos sujeitos. Sem nenhuma regra aplicável, vale o padrão (READ);
 * 4. READ é sempre mantido: a camada 2 só RETIRA escrita, não esconde conteúdo (quem não deve
 *    ver fica fora do share, na camada 1);
 * 5. pastas estruturais (raiz da obra, lista do template e **as pastas acima de qualquer regra
 *    restritiva**, para ela não ser contornada ao renomear a pasta-mãe) perdem UPDATE e DELETE: não podem ser
 *    excluídas nem renomeadas (em pastas, UPDATE = renomear; ADR-001, achado 2), mas mantêm
 *    CREATE se a regra der.
 */
final class PathRuleResolver {
	/** @var array<string, array<string, int>> sujeito → (caminho → bits) */
	private array $index = [];
	/** @var array<string, true> */
	private array $structural = [];

	/**
	 * @param iterable<PathRule> $rules regras (caminhos são normalizados aqui)
	 * @param iterable<string> $structuralPaths pastas que não podem ser excluídas nem renomeadas
	 * @param int $default permissões quando nenhuma regra se aplica
	 * @throws PathTraversalException se alguma regra tiver caminho inválido
	 */
	public function __construct(
		iterable $rules,
		iterable $structuralPaths = [],
		private readonly int $default = Permission::READ,
	) {
		foreach ($rules as $rule) {
			$path = self::normalize($rule->path);
			$this->index[$rule->subject][$path] = ($this->index[$rule->subject][$path] ?? 0) | $rule->permissions;
		}
		$this->structural[''] = true;
		foreach ($structuralPaths as $p) {
			$this->structural[self::normalize($p)] = true;
		}
		// Regra restritiva numa subpasta só vale se quem a trava não puder renomear nem excluir
		// as pastas acima dela: depois de renomear, o caminho novo deixaria de casar com a regra
		// (revisão N3 da fase 1, M2). Por isso as pastas acima dela também são estruturais.
		$full = Permission::UPDATE | Permission::CREATE | Permission::DELETE;
		foreach ($this->index as $paths) {
			foreach ($paths as $path => $bits) {
				if (($bits & $full) === $full) {
					continue;
				}
				$segments = explode('/', (string)$path);
				array_pop($segments);
				while ($segments !== []) {
					$this->structural[implode('/', $segments)] = true;
					array_pop($segments);
				}
			}
		}
	}

	/**
	 * Converte as regras gravadas (AclRule) para o formato do resolvedor.
	 *
	 * @param iterable<AclRule> $rules
	 * @return list<PathRule>
	 */
	public static function fromAclRules(iterable $rules): array {
		$out = [];
		foreach ($rules as $r) {
			$role = $r->getRole();
			$team = $r->getTeamId();
			$subject = match (true) {
				$role !== null && $team !== null => "role:$role@team:$team",
				$role !== null => "role:$role",
				$team !== null => "team:$team",
				default => null,
			};
			if ($subject !== null) {
				$out[] = new PathRule($subject, $r->getPath() ?? '', $r->getPermissions());
			}
		}
		return $out;
	}

	/**
	 * Sujeitos de um usuário a partir das participações ativas dele na obra.
	 *
	 * @param iterable<Member> $memberships
	 * @return list<string>
	 */
	public static function subjectsFor(iterable $memberships): array {
		$s = [];
		foreach ($memberships as $m) {
			$role = $m->getRole();
			$team = $m->getTeamId();
			$s["role:$role"] = true;
			if ($team !== null) {
				$s["team:$team"] = true;
				$s["role:$role@team:$team"] = true;
			}
		}
		return array_keys($s);
	}

	/**
	 * Normaliza um caminho relativo à raiz da obra: sem barras nas pontas, sem `.` e sem barras
	 * duplicadas; Unicode em NFC (forma usada pelo Nextcloud). Raiz = ''.
	 *
	 * @throws PathTraversalException com `..` ou byte nulo
	 */
	public static function normalize(string $path): string {
		if (str_contains($path, "\0")) {
			throw new PathTraversalException('Caminho com byte nulo');
		}
		if (class_exists(\Normalizer::class)) {
			$path = \Normalizer::normalize($path, \Normalizer::FORM_C) ?: $path;
		}
		$parts = [];
		foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}
			if ($seg === '..') {
				throw new PathTraversalException('Caminho com ".."');
			}
			$parts[] = $seg;
		}
		return implode('/', $parts);
	}

	/**
	 * Permissões efetivas (bits OCP) para o caminho e os sujeitos do usuário.
	 *
	 * @param list<string> $subjects ver subjectsFor()
	 * @throws PathTraversalException se o caminho for inválido
	 */
	public function resolve(string $path, array $subjects): int {
		$path = self::normalize($path);
		$result = 0;
		$matched = false;
		foreach ($subjects as $subject) {
			$best = $this->longestMatch($this->index[$subject] ?? [], $path);
			if ($best !== null) {
				$result |= $best;
				$matched = true;
			}
		}
		if (!$matched) {
			$result = $this->default;
		}
		$result |= Permission::READ;
		if (isset($this->structural[$path])) {
			$result &= ~(Permission::UPDATE | Permission::DELETE);
		}
		return $result;
	}

	/** Se o caminho é uma pasta estrutural (raiz incluída). */
	public function isStructural(string $path): bool {
		return isset($this->structural[self::normalize($path)]);
	}

	/**
	 * @param array<string, int> $rules caminho → bits
	 */
	private function longestMatch(array $rules, string $path): ?int {
		$bestLen = -1;
		$best = null;
		foreach ($rules as $rulePath => $bits) {
			$rulePath = (string)$rulePath;
			if ($rulePath === '' || $path === $rulePath || str_starts_with($path, $rulePath . '/')) {
				$len = strlen($rulePath);
				if ($len > $bestLen) {
					$bestLen = $len;
					$best = $bits;
				}
			}
		}
		return $best;
	}
}
