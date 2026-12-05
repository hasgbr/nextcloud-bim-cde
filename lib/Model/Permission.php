<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

use OCP\Constants;

/**
 * Bits de permissão do Nextcloud (iguais a `OCP\Constants::PERMISSION_*`) e utilitários.
 */
final class Permission {
	public const READ = Constants::PERMISSION_READ;
	public const UPDATE = Constants::PERMISSION_UPDATE;
	public const CREATE = Constants::PERMISSION_CREATE;
	public const DELETE = Constants::PERMISSION_DELETE;
	public const SHARE = Constants::PERMISSION_SHARE;
	public const ALL = Constants::PERMISSION_ALL;

	/** Leitura + compartilhamento: o que sobra de uma área somente leitura. */
	public const READ_ONLY = self::READ | self::SHARE;

	/** @codeCoverageIgnore classe só de constantes e funções estáticas */
	private function __construct() {
	}

	/** `true` se todos os bits de $required estão em $permissions. */
	public static function has(int $permissions, int $required): bool {
		return ($permissions & $required) === $required;
	}

	/**
	 * Forma DAV (`oc:permissions`) aproximada, para exibição (simulador de acesso).
	 *
	 * Segue OCP\Files\DavUtil::getDavPermissions sem as letras de share/montagem (S, M). O "N"
	 * (renomear) é aproximado por UPDATE; no servidor ele também depende da pasta-pai.
	 */
	public static function toDav(int $permissions, bool $isDirectory): string {
		$p = '';
		$p .= self::has($permissions, self::SHARE) ? 'R' : '';
		$p .= self::has($permissions, self::READ) ? 'G' : '';
		$p .= self::has($permissions, self::DELETE) ? 'D' : '';
		$p .= self::has($permissions, self::UPDATE) ? 'NV' : '';
		if ($isDirectory) {
			$p .= self::has($permissions, self::CREATE) ? 'CK' : '';
		} else {
			$p .= self::has($permissions, self::UPDATE) ? 'W' : '';
		}
		return $p;
	}
}
