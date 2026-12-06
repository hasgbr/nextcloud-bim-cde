<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

use OCP\IL10N;

/**
 * Códigos de adequação padrão (texto original do projeto, não copiado de norma). O banco guarda só o código
 * neutro (`coordination`, `as_built`…); o rótulo sai no idioma de quem lê. Uma obra pode acrescentar códigos
 * próprios em `bimcde_suitability_codes`, com rótulo em pt_BR e em inglês.
 */
final class SuitabilityCatalog {
	/** @var array<string, ContainerState> código → estado em que se aplica */
	private const BUILT_IN = [
		'coordination' => ContainerState::Shared,
		'information' => ContainerState::Shared,
		'review' => ContainerState::Shared,
		'contract_approval' => ContainerState::Published,
		'construction' => ContainerState::Published,
		'as_built' => ContainerState::Published,
	];

	/** @return array<string, ContainerState> */
	public static function builtIn(): array {
		return self::BUILT_IN;
	}

	public static function isBuiltIn(string $code): bool {
		return isset(self::BUILT_IN[$code]);
	}

	/** Rótulo de um código padrão no idioma de $l; `null` se o código não é padrão. */
	public static function label(string $code, IL10N $l): ?string {
		return match ($code) {
			'coordination' => $l->t('For coordination'),
			'information' => $l->t('For information'),
			'review' => $l->t('For review and comments'),
			'contract_approval' => $l->t('For contractual approval'),
			'construction' => $l->t('For construction'),
			'as_built' => $l->t('As built'),
			default => null,
		};
	}
}
