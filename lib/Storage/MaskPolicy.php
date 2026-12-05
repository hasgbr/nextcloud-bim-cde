<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Storage;

use Closure;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Service\PathRuleResolver;
use Throwable;

/**
 * Máscara de bits de uma montagem de share para um usuário (camada 2, ADR-001).
 *
 * Classe sem dependência do Nextcloud: recebe, de forma preguiçosa, as "ligações" entre a raiz do
 * share e as obras mascaradas do dono (calculadas pelo ProjectMountResolver na primeira consulta)
 * e responde `maskFor(caminho no share)`.
 *
 * Relação entre o share e cada obra (caminhos relativos à home do dono, sem barras nas pontas):
 * - **dentro**: o share é a pasta da obra ou uma pasta dentro dela (`offset` = caminho do share
 *   relativo à raiz da obra). Caminho da obra = `offset/<caminho no share>`.
 * - **contém**: a obra está dentro do share (`offset` = caminho da raiz da obra relativo ao share).
 *   Caminhos dentro da obra são mascarados; as pastas **acima** da obra (ancestrais, dentro do
 *   share) perdem UPDATE, DELETE e SHARE, para que ninguém renomeie, apague ou compartilhe por
 *   link a pasta que contém a obra (o acesso por link não passa pela máscara; ADR-001 achado 3).
 * - fora de qualquer obra: sem máscara.
 *
 * Dentro da obra: `PathRuleResolver` com os sujeitos do usuário, sempre sem SHARE (o modo legado
 * não permite reshare nem link; ADR-001 achado 3).
 *
 * Fail-closed: se o cálculo das ligações falhar, ou se o caminho for inválido, a máscara é READ
 * (nada de escrita), e o erro é entregue ao `$onError` para registro.
 */
final class MaskPolicy {
	public const RELATION_INSIDE = 'inside';
	public const RELATION_CONTAINS = 'contains';
	/** Ancestrais da obra dentro do share: podem receber itens, mas não ser renomeados, apagados nem compartilhados. */
	public const ANCESTOR_MASK = Permission::READ | Permission::CREATE;

	/** @var ?list<array{relation: string, offset: string, resolver: PathRuleResolver, subjects: list<string>}> */
	private ?array $bindings = null;
	private bool $failed = false;

	/**
	 * @param Closure(): list<array{relation: string, offset: string, resolver: PathRuleResolver, subjects: list<string>}> $loader
	 * @param ?Closure(Throwable): void $onError
	 */
	public function __construct(
		private readonly Closure $loader,
		private readonly ?Closure $onError = null,
	) {
	}

	/**
	 * Máscara para um caminho relativo à raiz do share ('' = a raiz).
	 *
	 * O wrapper faz AND desta máscara com as permissões do storage: ela só retira bits.
	 */
	public function maskFor(string $sharePath): int {
		$bindings = $this->bindings();
		if ($this->failed) {
			return Permission::READ;
		}
		try {
			$path = PathRuleResolver::normalize($sharePath);
		} catch (PathTraversalException) {
			return Permission::READ;
		}
		foreach ($bindings as $b) {
			$projectPath = self::projectPath($b['relation'], $b['offset'], $path);
			if ($projectPath === null) {
				if ($b['relation'] === self::RELATION_CONTAINS && self::isAncestor($path, $b['offset'])) {
					return self::ANCESTOR_MASK;
				}
				continue;
			}
			try {
				return $b['resolver']->resolve($projectPath, $b['subjects']) & ~Permission::SHARE;
			} catch (PathTraversalException) {
				return Permission::READ;
			}
		}
		return Permission::ALL;
	}

	/** Se alguma obra mascarada tem relação com este share (senão o wrapper é inócuo). */
	public function isActive(): bool {
		return $this->failed || $this->bindings() !== [];
	}

	/**
	 * Caminho relativo à raiz da obra, ou null se o caminho do share está fora dela.
	 */
	public static function projectPath(string $relation, string $offset, string $sharePath): ?string {
		if ($relation === self::RELATION_INSIDE) {
			return $offset === '' ? $sharePath : ($sharePath === '' ? $offset : $offset . '/' . $sharePath);
		}
		if ($offset === '' || $sharePath === $offset) {
			return $offset === '' ? $sharePath : '';
		}
		return str_starts_with($sharePath, $offset . '/') ? substr($sharePath, strlen($offset) + 1) : null;
	}

	/** Se `$path` é uma pasta acima de `$root` (ambos relativos à raiz do share). */
	public static function isAncestor(string $path, string $root): bool {
		return $root !== '' && $path !== $root && ($path === '' || str_starts_with($root, $path . '/'));
	}

	/**
	 * Relação entre a pasta do share e a pasta da obra (caminhos relativos à home do dono).
	 *
	 * @return ?array{relation: string, offset: string} null se não têm relação
	 */
	public static function relate(string $shareRel, string $rootRel): ?array {
		$shareRel = trim($shareRel, '/');
		$rootRel = trim($rootRel, '/');
		if ($shareRel === $rootRel) {
			return ['relation' => self::RELATION_INSIDE, 'offset' => ''];
		}
		if ($rootRel === '' || str_starts_with($shareRel, $rootRel . '/')) {
			return ['relation' => self::RELATION_INSIDE, 'offset' => $rootRel === '' ? $shareRel : substr($shareRel, strlen($rootRel) + 1)];
		}
		if ($shareRel === '' || str_starts_with($rootRel, $shareRel . '/')) {
			return ['relation' => self::RELATION_CONTAINS, 'offset' => $shareRel === '' ? $rootRel : substr($rootRel, strlen($shareRel) + 1)];
		}
		return null;
	}

	/** @return list<array{relation: string, offset: string, resolver: PathRuleResolver, subjects: list<string>}> */
	private function bindings(): array {
		if ($this->bindings === null) {
			try {
				$this->bindings = ($this->loader)();
			} catch (Throwable $e) {
				$this->bindings = [];
				$this->failed = true;
				if ($this->onError !== null) {
					($this->onError)($e);
				}
			}
		}
		return $this->bindings;
	}
}
